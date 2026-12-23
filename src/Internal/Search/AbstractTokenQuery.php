<?php

declare(strict_types=1);

namespace Loupe\Loupe\Internal\Search;

use Doctrine\DBAL\Query\QueryBuilder;
use Loupe\Loupe\Internal\Engine;
use Loupe\Loupe\Internal\Index\IndexInfo;
use Loupe\Loupe\Internal\Search\FilterBuilder\FilterBuilder;
use Loupe\Matcher\Tokenizer\Token;
use Loupe\Matcher\Tokenizer\TokenCollection;

abstract class AbstractTokenQuery
{
    /**
     * Limit how many leading chars we may trim for the last token when looking
     * up cached snapshots. This improves cache reuse for incremental typing by
     * allowing matches from a recent shorter suffix (up to 2 chars trimmed).
     */
    private const MAX_PREFIX_CHARS_TO_TRIM_FOR_LAST_TOKEN_CACHE_REUSE = 2;

    protected const CTE_CANDIDATE_DOCUMENTS = '_cte_candidate_documents';

    protected readonly TokenCollection $tokens;

    protected readonly AbstractQueryParameters $queryParameters;

    /**
     * @param Searcher<AbstractQueryParameters> $searcher
     */
    public function __construct(
        protected readonly Engine $engine,
        protected readonly Searcher $searcher,
        private readonly FilterBuilder $filterBuilder,
        protected readonly bool $offsets,
    ) {
        $this->tokens = $searcher->getSearchTokens();
        $this->queryParameters = $searcher->getQueryParameters();
    }

    abstract public function build(): void;

    abstract public function matchingDocuments(): string;

    /**
     * @param 'positions'|'relevance' $column
     */
    abstract public function aggregateColumn(Token $token, string $column): string|null;

    protected function joinAggregate(Cte $aggregate): void
    {
        $this->searcher->addCTE($aggregate);
        $this->searcher->requireMatchesJoin();

        $name = $aggregate->getName();
        $this->searcher->getQueryBuilder()->leftJoin(Searcher::CTE_MATCHES, $name, $name, $name.'.document_id = '.Searcher::CTE_MATCHES.'.document_id');
    }

    protected function createTermDocumentAggregateQuery(string $matchesCte): QueryBuilder
    {
        $qb = $this->engine->getConnection()->createQueryBuilder()
            ->select('dm.document')
            ->from($matchesCte, 'dm')
            ->groupBy('dm.document')
        ;

        $relevance = "group_concat(dm.position || ':' || dm.attribute || ':' || dm.typos)";

        if ($this->needsFoldingState()) {
            $relevance .= " || '|' || COALESCE(MAX(dm.exact_match), 0)";
        }

        $qb->addSelect($relevance.' AS relevance');

        if ($this->offsets) {
            $qb->addSelect("GROUP_CONCAT(dm.attribute || ':' || dm.position || ':' || dm.start || ':' || dm.end) AS positions");
        }

        // Do not aggregate positions for documents excluded by the user filters
        if ('' !== $this->queryParameters->getFilter()) {
            // Single-token matches are cheap, avoid copying the multi-token search into every aggregate
            $source = $this->tokens->count() < 2
                ? 'SELECT document_id FROM '.Searcher::CTE_MATCHES
                : $this->filterBuilder->buildFrom();

            $qb->andWhere('dm.document IN ('.$source.')');
        }

        return $qb;
    }

    protected function needsFoldingState(): bool
    {
        return \in_array('exactness', $this->engine->getConfiguration()->getRankingRules(), true);
    }

    /**
     * If typo tolerance is disabled or neither, exactness nor typo are part of the ranking rules, we can omit
     * calculating the info for better performance.
     */
    protected function needsTypoCount(): bool
    {
        $configuration = $this->engine->getConfiguration();

        if ($configuration->getTypoTolerance()->isDisabled()) {
            return false;
        }

        return \in_array('exactness', $configuration->getRankingRules(), true) || \in_array('typo', $configuration->getRankingRules(), true);
    }

    /**
     * @return non-empty-list<string>
     */
    protected function createTermConditions(Token $token): array
    {
        $isLastToken = $token === $this->tokens->last();
        $alias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS);

        if ($token->isPartOfPhrase()) {
            return [$alias.'.term = '.$this->searcher->bindQueryParameter($token->getTerm())];
        }

        $conditions = [$this->createWherePartForTerm($token->getTerm(), false, $isLastToken)];

        // Consider variants only if not part of a phrase search
        foreach ($token->getVariants() as $term) {
            $conditions[] = $this->createWherePartForTerm($term, false, $isLastToken);
        }

        // Prefix search
        if (
            $isLastToken
            && $token->getLength() >= $this->engine->getConfiguration()->getMinTokenLengthForPrefixSearch()
        ) {
            // With typo tolerance on prefix search requires searching the prefix tables as well
            if ($this->engine->getConfiguration()->getTypoTolerance()->isEnabledForPrefixSearch()) {
                $conditions[] = $this->createWherePartForTerm($token->getTerm(), true, $isLastToken);
            } else {
                $conditions[] = $alias.'.term GLOB '.$this->searcher->bindQueryParameter($token->getTerm().'*');
            }
        }

        return $conditions;
    }

    /**
     * @param array<int> $states
     */
    private function createStatesMatchWhere(array $states, string $table, string $term): string
    {
        /*
         * WHERE
         *     state IN (:states)
         *     AND
         *     LENGTH(term) >= <term> - <lev-distance>
         *     AND
         *     LENGTH(term) <= <term> + <lev-distance>
         *     AND
         *     loupe_max_levenshtein(<term>, $termColumnName, <distance>)
         */
        $alias = $this->engine->getIndexInfo()->getAliasForTable($table);
        $length = mb_strlen($term, 'UTF-8');
        $levenshteinDistance = $this->engine->getConfiguration()->getTypoTolerance()->getLevenshteinDistanceForTerm($term);
        $column = IndexInfo::TABLE_NAME_TERMS === $table ? 'term' : 'prefix';

        $where = [$alias.'.state IN ('.implode(',', $states).')'];
        $where[] = $alias.'.length >= '.($length - 1);
        $where[] = $alias.'.length <= '.($length + 1);
        $where[] = \sprintf(
            'loupe_max_levenshtein(%s, %s.%s, %d, %s)',
            $this->searcher->bindQueryParameter($term),
            $alias,
            $column,
            $levenshteinDistance,
            $this->engine->getConfiguration()->getTypoTolerance()->firstCharTypoCountsDouble() ? 'true' : 'false',
        );

        return implode(' AND ', $where);
    }

    private function createWherePartForTerm(string $term, bool $prefix, bool $isLastToken): string
    {
        $alias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS);
        $exact = $alias.'.term = '.$this->searcher->bindQueryParameter($term);

        /*
         * Without prefix:
         *
         *     term = '<term>'
         *
         * With prefix:
         *
         *     (term = '<term>' OR term GLOB '<term>*')
         */
        if ($prefix) {
            $exact = '( '.$exact.' OR '.$alias.'.term GLOB '.$this->searcher->bindQueryParameter($term.'*').' )';
        }

        // Skip state lookups when typo tolerance is disabled
        $levenshteinDistance = $this->engine->getConfiguration()->getTypoTolerance()->getLevenshteinDistanceForTerm($term);

        if (0 === $levenshteinDistance) {
            return $exact;
        }

        $states = $this->engine->getStateSetIndex()->findMatchingStates(
            $term,
            $levenshteinDistance,
            1,
            $isLastToken ? self::MAX_PREFIX_CHARS_TO_TRIM_FOR_LAST_TOKEN_CACHE_REUSE : 0,
        );

        // No result possible, we add AND 1=0 to ensure no results
        if ([] === $states) {
            return $exact.' AND 1=0';
        }

        return $exact.' OR '.$this->stateConditions($term, $states, $prefix);
    }

    /**
     * @param array<int> $states
     */
    private function stateConditions(string $term, array $states, bool $prefix): string
    {
        $where = [];

        /*
         * Without prefix:
         *
         *     <states-match-terms-table-query>
         *
         * With prefix:
         *
         *     (<states-match-terms-table-query> OR <states-match-prefixes-table-query>)
         */
        if ($prefix) {
            $where[] = '(';
        }

        $where[] = $this->createStatesMatchWhere(
            $states,
            IndexInfo::TABLE_NAME_TERMS,
            $term,
        );

        if ($prefix) {
            $where[] = 'OR';
            $where[] = \sprintf(
                '%s.id IN (SELECT %s.term FROM %s %s WHERE %s.prefix IN (SELECT %s.id FROM %s %s WHERE %s))',
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS),
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_PREFIXES_TERMS),
                IndexInfo::TABLE_NAME_PREFIXES_TERMS,
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_PREFIXES_TERMS),
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_PREFIXES_TERMS),
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_PREFIXES),
                IndexInfo::TABLE_NAME_PREFIXES,
                $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_PREFIXES),
                $this->createStatesMatchWhere(
                    $states,
                    IndexInfo::TABLE_NAME_PREFIXES,
                    $term,
                ),
            );

            $where[] = ')';
        }

        return implode(' ', $where);
    }
}
