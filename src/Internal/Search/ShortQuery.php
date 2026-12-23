<?php

declare(strict_types=1);

namespace Loupe\Loupe\Internal\Search;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Loupe\Loupe\Internal\Index\IndexInfo;
use Loupe\Loupe\SearchParameters;
use Loupe\Matcher\Tokenizer\Phrase;
use Loupe\Matcher\Tokenizer\Token;

/**
 * Per-token pipeline:
 *
 *   _cte_term_matches_<token> (term ids matching the token, including typo/prefix variants)
 *     -> _cte_term_documents_<token> (distinct documents containing any of those terms)
 *          -> _cte_candidate_documents (UNION of every token's term-documents = "matches any term")
 *               -> _cte_term_document_matches_<token> (per-token positional matches, restricted to candidate documents)
 *                    -> _cte_matches (final per-document aggregation feeding ranking/selection)
 *
 * Ranking and formatting share one aggregate per token to avoid expanding the same positional chain twice
 */
final class ShortQuery extends AbstractTokenQuery
{
    private const CTE_TERM_DOCUMENT_MATCHES_PREFIX = '_cte_term_document_matches_';

    private const CTE_TERM_DOCUMENTS_PREFIX = '_cte_term_documents_';

    private const CTE_TERM_MATCHES_PREFIX = '_cte_term_matches_';

    public function build(): void
    {
        $this->addTermMatchesCTEs();
        $this->addTermDocumentsCTEs();
        $this->addTermDocumentMatchesCTEs();
    }

    public function aggregateColumn(Token $token, string $column): string|null
    {
        $matchesCte = $this->getCTENameForToken(self::CTE_TERM_DOCUMENT_MATCHES_PREFIX, $token);

        if (!$this->searcher->hasCTE($matchesCte)) {
            return null;
        }

        $aggregateCte = $this->getCTENameForToken('_cte_term_document_aggregate_', $token);

        if (!$this->searcher->hasCTE($aggregateCte)) {
            $columns = ['document_id', 'relevance'];

            if ($this->offsets) {
                $columns[] = 'positions';
            }

            $this->joinAggregate(new Cte($aggregateCte, $columns, $this->createTermDocumentAggregateQuery($matchesCte)));
        }

        return $aggregateCte.'.'.$column;
    }

    public function matchingDocuments(): string
    {
        if ($this->tokens->empty()) {
            return '';
        }

        $conditions = $this->createTokenConditions();

        $strategy = $this->queryParameters instanceof SearchParameters
            ? MatchingStrategy::from($this->queryParameters->getMatchingStrategy())
            : MatchingStrategy::Any;

        $positiveOperator = match ($strategy) {
            MatchingStrategy::All => ' AND ',
            MatchingStrategy::Any => ' OR ',
        };

        // Fast path: "any" strategy, only positive single-token groups: use _cte_candidate_documents directly
        if (
            MatchingStrategy::Any === $strategy
            && [] === $conditions['negative']
            && [] !== $conditions['positive']
            && $this->searcher->hasCTE(self::CTE_CANDIDATE_DOCUMENTS)
            && [] === array_filter($this->tokens->all(), static fn (Token $token) => $token->isPartOfPhrase())
        ) {
            return \sprintf('SELECT document AS document_id FROM %s', self::CTE_CANDIDATE_DOCUMENTS);
        }

        $documentsAlias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_DOCUMENTS);

        $qb = $this->engine->getConnection()->createQueryBuilder()
            ->select($documentsAlias.'._id AS document_id')
            ->from(IndexInfo::TABLE_NAME_DOCUMENTS, $documentsAlias)
        ;

        foreach ([implode($positiveOperator, $conditions['positive']), implode(' AND ', $conditions['negative'])] as $where) {
            if ('' !== $where) {
                $qb->andWhere('('.$where.')');
            }
        }

        return $qb->getSQL();
    }

    /**
     * @return array{positive: list<string>, negative: list<string>}
     */
    private function createTokenConditions(): array
    {
        $conditions = ['positive' => [], 'negative' => []];

        foreach ($this->tokens->phraseGroups() as $tokenOrPhrase) {
            $statements = [];

            foreach ($tokenOrPhrase->all() as $token) {
                $statements[] = $this->createTermDocumentMatchesCTECondition($token);
            }

            // The final positional CTE proves that all preceding phrase tokens matched in order
            // For negation, every token may exist independently as long as the exact phrase does not
            if ($tokenOrPhrase instanceof Phrase) {
                $statements = \array_slice($statements, -1);
            }

            if (\count(array_filter($statements))) {
                $key = $tokenOrPhrase->isNegated() ? 'negative' : 'positive';
                $conditions[$key][] = '('.implode(' AND ', $statements).')';
            }
        }

        return $conditions;
    }

    private function getCTENameForToken(string $prefix, Token $token): string
    {
        // For debugging, append the token term to the generated name
        return $prefix.$token->getId();
    }

    private function addTermDocumentMatchesCTE(Token $token, Token|null $previousPhraseToken): void
    {
        // No term matches CTE -> no term document matches CTE
        $termMatchesCTE = $this->getCTENameForToken(self::CTE_TERM_MATCHES_PREFIX, $token);

        if (!$this->searcher->hasCTE($termMatchesCTE)) {
            return;
        }

        $termsDocumentsAlias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS_DOCUMENTS);

        $cteSelectQb = $this->positionQuery($token, $termMatchesCTE, $termsDocumentsAlias);
        $isPhraseContinuation = $token->isPartOfPhrase() && !$token->startsPhrase() && null !== $previousPhraseToken;

        if ($isPhraseContinuation) {
            $this->joinPhrase($cteSelectQb, $termMatchesCTE, $previousPhraseToken);
        } else {
            $this->addTermDocumentsJoin($cteSelectQb, $termMatchesCTE, $termsDocumentsAlias);
        }

        // Only multi-token searches need the shared candidate set
        // Phrase continuations already inherit the restriction through the join
        if ($this->tokens->count() > 1 && !$isPhraseContinuation) {
            if (!$this->ensureSharedCandidateDocumentsCTE()) {
                return;
            }

            $cteSelectQb->where(\sprintf(
                '%s.document IN (SELECT document FROM %s)',
                $termsDocumentsAlias,
                self::CTE_CANDIDATE_DOCUMENTS,
            ));
        }

        if (['*'] !== $this->queryParameters->getAttributesToSearchOn()) {
            $cteSelectQb->andWhere(\sprintf(
                $termsDocumentsAlias.'.attribute IN (%s)',
                $this->searcher->bindQueryParameter($this->queryParameters->getAttributesToSearchOn(), ArrayParameterType::STRING),
            ));
        }

        $cteName = $this->getCTENameForToken(self::CTE_TERM_DOCUMENT_MATCHES_PREFIX, $token);

        // loupe_levensthein calls prevent SQLite from materializing phrase-position subqueries
        // so we force materialization to avoid re-evaluation per row and use temp b-trees instead
        $materialized = $token->isPartOfPhrase() ? true : null;

        $this->searcher->addCTE(new Cte($cteName, $this->positionColumns(), $cteSelectQb, [], $materialized));
    }

    private function positionQuery(Token $token, string $termMatchesCTE, string $termsDocumentsAlias): QueryBuilder
    {
        // Skip start/end columns unless formatting/highlighting/positions are requested
        $cteSelectQb = $this->engine->getConnection()->createQueryBuilder();
        $cteSelectQb->addSelect($termsDocumentsAlias.'.document');
        $cteSelectQb->addSelect($termsDocumentsAlias.'.attribute');
        $cteSelectQb->addSelect($termsDocumentsAlias.'.position');
        if ($this->offsets) {
            $cteSelectQb->addSelect($termsDocumentsAlias.'.start');
            $cteSelectQb->addSelect($termsDocumentsAlias.'.end');
        }

        if ($this->needsTypoCount()) {
            $cteSelectQb->addSelect(\sprintf('%s.typos AS typos', $termMatchesCTE));
        } else {
            $cteSelectQb->addSelect('0 AS typos');
        }

        if ($this->needsFoldingState()) {
            $cteSelectQb->addSelect(\sprintf(
                'CASE WHEN %s.is_exact_term = 1 AND %s.folded = %s THEN 1 ELSE 0 END AS exact_match',
                $termMatchesCTE,
                $termsDocumentsAlias,
                $token->wasFolded() ? '1' : '0',
            ));
        }

        return $cteSelectQb;
    }

    private function joinPhrase(QueryBuilder $cteSelectQb, string $termMatchesCTE, Token $previousPhraseToken): void
    {
        $termsDocumentsAlias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS_DOCUMENTS);

        // Continuing inside "a phrase": drive query from small materialized previous token's match CTE
        // Use CROSS JOIN instead of INNER JOIN to pin join order and avoid full scans for common words like "his"
        $previousPhraseCte = $this->getCTENameForToken(self::CTE_TERM_DOCUMENT_MATCHES_PREFIX, $previousPhraseToken);
        $previousPhraseAlias = $previousPhraseCte.'_prev';

        $cteSelectQb->from(\sprintf(
            '%s %s'
            .' CROSS JOIN %s'
            .' CROSS JOIN %s %s INDEXED BY '.$this->engine->getIndexInfo()->getTermsDocumentsSearchIndexName()
            .' ON %s.id = %s.term'
            .' AND %s.document = %s.document'
            .' AND %s.attribute = %s.attribute'
            .' AND %s.position = %s.position + 1',
            $previousPhraseCte,
            $previousPhraseAlias,
            $termMatchesCTE,
            IndexInfo::TABLE_NAME_TERMS_DOCUMENTS,
            $termsDocumentsAlias,
            $termMatchesCTE,
            $termsDocumentsAlias,
            $termsDocumentsAlias,
            $previousPhraseAlias,
            $termsDocumentsAlias,
            $previousPhraseAlias,
            $termsDocumentsAlias,
            $previousPhraseAlias,
        ));
    }

    /**
     * @return list<string>
     */
    private function positionColumns(): array
    {
        $columns = ['document', 'attribute', 'position'];
        if ($this->offsets) {
            $columns[] = 'start';
            $columns[] = 'end';
        }

        $columns[] = 'typos';
        if ($this->needsFoldingState()) {
            $columns[] = 'exact_match';
        }

        return $columns;
    }

    private function addTermDocumentsJoin(QueryBuilder $queryBuilder, string $termMatchesCTE, string $termsDocumentsAlias): void
    {
        // Pin the join order so SQLite never scans every term occurrence instead of starting from the matched terms
        $queryBuilder->from(\sprintf(
            '%s CROSS JOIN %s %s INDEXED BY '.$this->engine->getIndexInfo()->getTermsDocumentsSearchIndexName().' ON %s.id = %s.term',
            $termMatchesCTE,
            IndexInfo::TABLE_NAME_TERMS_DOCUMENTS,
            $termsDocumentsAlias,
            $termMatchesCTE,
            $termsDocumentsAlias,
        ));
    }

    private function addTermDocumentMatchesCTEs(): void
    {
        $previousPhraseToken = null;

        foreach ($this->tokens->all() as $token) {
            $this->addTermDocumentMatchesCTE($token, $previousPhraseToken);

            $previousPhraseToken = $token->isPartOfPhrase() ? $token : null;
        }
    }

    private function addTermDocumentsCTE(Token $token): void
    {
        // No term matches CTE -> no term documents CTE
        $termMatchesCTE = $this->getCTENameForToken(self::CTE_TERM_MATCHES_PREFIX, $token);

        if (!$this->searcher->hasCTE($termMatchesCTE)) {
            return;
        }

        $termsDocumentsAlias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS_DOCUMENTS);

        $cteSelectQb = $this->engine->getConnection()->createQueryBuilder();
        $cteSelectQb->select($termsDocumentsAlias.'.document')->distinct();

        $cteSelectQb->from(IndexInfo::TABLE_NAME_TERMS_DOCUMENTS, $termsDocumentsAlias);
        $cteSelectQb->where(\sprintf('%s.term IN (SELECT id FROM %s)', $termsDocumentsAlias, $termMatchesCTE));

        if (['*'] !== $this->queryParameters->getAttributesToSearchOn()) {
            $cteSelectQb->andWhere(\sprintf(
                $termsDocumentsAlias.'.attribute IN (%s)',
                $this->searcher->bindQueryParameter($this->queryParameters->getAttributesToSearchOn(), ArrayParameterType::STRING),
            ));
        }

        // Only apply max total hits to search queries
        if ($this->queryParameters instanceof SearchParameters) {
            $cteSelectQb->setMaxResults($this->engine->getConfiguration()->getMaxTotalHits());
        }

        $this->searcher->addCTE(new Cte(
            $this->getCTENameForToken(self::CTE_TERM_DOCUMENTS_PREFIX, $token),
            ['document'],
            $cteSelectQb,
        ));
    }

    private function addTermDocumentsCTEs(): void
    {
        foreach ($this->tokens->all() as $token) {
            $this->addTermDocumentsCTE($token);
        }
    }

    /**
     * @param list<string> $selects
     */
    private function createTermMatchesCte(Token $token, array $selects): Cte
    {
        // Precompute per-term typos + is_exact_term so _cte_term_document_matches_N can join this tiny CTE instead of the big `terms` table
        $queryTermParam = $this->searcher->bindQueryParameter($token->getTerm());
        $firstCharDouble = $this->engine->getConfiguration()->getTypoTolerance()->firstCharTypoCountsDouble() ? 'true' : 'false';
        $unionSql = implode(' UNION ALL ', $selects);
        $mayContainDuplicates = \count($selects) > 1;

        $typos = \sprintf('loupe_levensthein(inner_terms.term, %s, %s)', $queryTermParam, $firstCharDouble);
        $isExactTerm = \sprintf('CASE WHEN inner_terms.term = %s THEN 1 ELSE 0 END', $queryTermParam);
        if ($mayContainDuplicates) {
            $typos = 'MIN('.$typos.')';
            $isExactTerm = 'MAX('.$isExactTerm.')';
        }

        $cteSelectQb = $this->engine->getConnection()->createQueryBuilder();
        $cteSelectQb->select('inner_terms.id AS id');
        $cteSelectQb->addSelect($typos.' AS typos');
        $cteSelectQb->addSelect($isExactTerm.' AS is_exact_term');
        $cteSelectQb->from('('.$unionSql.')', 'inner_terms');
        if ($mayContainDuplicates) {
            $cteSelectQb->groupBy('inner_terms.id');
        }

        return new Cte(
            $this->getCTENameForToken(self::CTE_TERM_MATCHES_PREFIX, $token),
            ['id', 'typos', 'is_exact_term'],
            $cteSelectQb,
            [],
            // Aggregation already materializes multiple inputs. Keep the same evaluation boundary for one unique input
            $mayContainDuplicates ? null : true,
        );
    }

    private function addTermMatchesCTEs(): void
    {
        foreach ($this->tokens->all() as $token) {
            $conditions = $this->createTermConditions($token);
            $selects = array_map($this->createTermMatchesSelect(...), $conditions);
            $this->searcher->addCTE($this->createTermMatchesCte($token, $selects));
        }
    }

    private function createTermDocumentMatchesCTECondition(Token $token): string|null
    {
        $usePositionAwareMatches = $token->isPartOfPhrase();

        $cteName = $this->getCTENameForToken(
            $usePositionAwareMatches ? self::CTE_TERM_DOCUMENT_MATCHES_PREFIX : self::CTE_TERM_DOCUMENTS_PREFIX,
            $token,
        );

        if (!$this->searcher->hasCTE($cteName)) {
            return null;
        }

        $subSelect = $usePositionAwareMatches ? 'SELECT DISTINCT document FROM ' : 'SELECT document FROM ';

        return \sprintf(
            '%s._id %s (%s%s)',
            $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_DOCUMENTS),
            $token->isNegated() ? 'NOT IN' : 'IN',
            $subSelect,
            $cteName,
        );
    }

    private function createTermMatchesSelect(string $condition): string
    {
        $termsAlias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS);

        return $this->engine->getConnection()->createQueryBuilder()
            ->select($termsAlias.'.id', $termsAlias.'.term')
            ->from(IndexInfo::TABLE_NAME_TERMS, $termsAlias)
            ->where($condition)
            ->getSQL()
        ;
    }

    /**
     * Lazily build the shared "_cte_candidate_documents" CTE: set of documents matching ANY query term
     * (the UNION of every token's _cte_term_documents_* list), and reports whether such a set exists.
     * Done so that SQLite can satisfy each token with a single index lookup by computing the union once.
     *
     * @return bool true when a candidate set exists, false when no token has a term-documents CTE
     */
    private function ensureSharedCandidateDocumentsCTE(): bool
    {
        if ($this->searcher->hasCTE(self::CTE_CANDIDATE_DOCUMENTS)) {
            return true;
        }

        // Collect each token's document list (their UNION is the "matches any term" candidate set)
        $unionParts = [];

        foreach ($this->tokens->all() as $otherToken) {
            $cteName = $this->getCTENameForToken(self::CTE_TERM_DOCUMENTS_PREFIX, $otherToken);
            if (!$this->searcher->hasCTE($cteName)) {
                continue;
            }

            $unionParts[] = 'SELECT document FROM '.$cteName;
        }

        if ([] === $unionParts) {
            return false;
        }

        $cteSelectQb = $this->engine->getConnection()->createQueryBuilder();
        $cteSelectQb->select('document');
        $cteSelectQb->from('('.implode(' UNION ALL ', $unionParts).') candidates');

        $this->searcher->addCTE(new Cte(self::CTE_CANDIDATE_DOCUMENTS, ['document'], $cteSelectQb));

        return true;
    }
}
