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
 * Share term and position rows across tokens so SQLite expands a fixed number
 * of CTE references regardless of phrase length.
 */
final class LongQuery extends AbstractTokenQuery
{
    private const AGGREGATES = '_cte_aggregates';

    private const POSITIONS = '_cte_positions';

    public function build(): void
    {
        $typos = $this->needsTypoCount();
        $terms = [];
        $phrases = [];

        foreach ($this->tokens->phraseGroups() as $group) {
            $previous = 'NULL';

            foreach ($group->all() as $token) {
                if ($group instanceof Phrase) {
                    $phrases[] = \sprintf(
                        '(%d, %d, %s, %s)',
                        $token->getId(),
                        $token->wasFolded(),
                        $this->searcher->bindQueryParameter($token->getTerm()),
                        $previous,
                    );

                    $previous = (string) $token->getId();
                } else {
                    $terms[] = $this->termSelect($token, $this->createTermConditions($token), $typos);
                }
            }
        }

        $phrasesOnly = [] === $terms;

        // Quoted tokens only match their literal terms, including repeated words
        if ([] !== $phrases) {
            $this->searcher->addCTE(new Cte('_cte_phrase_tokens', ['token', 'folded', 'word', 'previous'], 'VALUES '.implode(', ', $phrases)));
            $terms[] = 'SELECT p.token, p.folded, t.id, 0, 1, p.previous FROM _cte_phrase_tokens p CROSS JOIN '.IndexInfo::TABLE_NAME_TERMS.' t ON t.term = p.word';
        }

        $this->searcher->addCTE(new Cte('_cte_terms', ['token', 'folded', 'id', 'typos', 'exact_term', 'previous'], implode(' UNION ALL ', $terms), [], true));
        $attributes = $this->queryParameters->getAttributesToSearchOn();
        $restriction = ['*'] === $attributes ? '' : ' AND attribute IN ('.$this->searcher->bindQueryParameter($attributes, ArrayParameterType::STRING).')';

        $this->addCandidates($restriction, $phrasesOnly);
        $this->addPositions($restriction, [] !== $phrases);
    }

    public function aggregateColumn(Token $token, string $column): string
    {
        if (!$this->searcher->hasCTE(self::AGGREGATES)) {
            $rows = $this->createTermDocumentAggregateQuery(self::POSITIONS);
            $rows->addSelect('dm.token')->addGroupBy('dm.token');

            $this->joinAggregate($this->aggregate($rows));
        }

        return self::AGGREGATES.'.'.$column.'_'.$token->getId();
    }

    private function aggregate(QueryBuilder $rows): Cte
    {
        $fields = ['relevance'];

        if ($this->offsets) {
            $fields[] = 'positions';
        }

        $this->searcher->addCTE(new Cte('_cte_aggregate_rows', ['document', ...$fields, 'token'], $rows));

        $query = $this->engine->getConnection()->createQueryBuilder()
            ->select('document')
            ->from('_cte_aggregate_rows')
            ->groupBy('document')
        ;

        $columns = ['document_id'];

        // Pivot once so ranking and highlighting share one join even beyond SQLite's 64-table limit
        foreach ($this->tokens->all() as $token) {
            foreach ($fields as $field) {
                $query->addSelect(\sprintf('MAX(%s) FILTER (WHERE token = %d)', $field, $token->getId()));
                $columns[] = $field.'_'.$token->getId();
            }
        }

        return new Cte(self::AGGREGATES, $columns, $query);
    }

    public function matchingDocuments(): string
    {
        $phrases = [];
        $words = [];
        $negative = [];
        $positive = 0;

        foreach ($this->tokens->phraseGroups() as $group) {
            if ($group instanceof Phrase) {
                // Only the last token proves adjacency for the whole phrase
                $last = $group->last();

                if (null === $last) {
                    continue;
                }

                $id = $last->getId();
                $phrases[] = $id;
            } else {
                $id = $group->getId();
                $words[] = $id;
            }

            if ($group->isNegated()) {
                $negative[] = $id;
            } else {
                ++$positive;
            }
        }

        $sql = $this->selectGroupMatches($words, $phrases);

        if (0 === $positive) {
            return 'SELECT _id AS document_id FROM '.IndexInfo::TABLE_NAME_DOCUMENTS.' WHERE _id NOT IN ('.$sql.')';
        }

        $params = $this->queryParameters;
        $all = $params instanceof SearchParameters && MatchingStrategy::All->value === $params->getMatchingStrategy();

        if (!$all && [] === $negative) {
            return $sql;
        }

        $sql .= ' GROUP BY document HAVING COUNT(DISTINCT token) >= '.($all ? $positive : 1);

        return [] === $negative ? $sql : $sql.' AND MAX(token IN ('.implode(',', $negative).')) = 0';
    }

    /**
     * @param list<int> $words
     * @param list<int> $phrases
     */
    private function selectGroupMatches(array $words, array $phrases): string
    {
        $sources = [];

        if ([] !== $words) {
            $sources[] = 'SELECT token, document FROM '.self::CTE_CANDIDATE_DOCUMENTS.' WHERE token IN ('.implode(',', $words).')';
        }

        if ([] !== $phrases) {
            $sources[] = 'SELECT token, document FROM '.self::POSITIONS.' WHERE token IN ('.implode(',', $phrases).')';
        }

        return 'SELECT document AS document_id FROM ('.implode(' UNION ALL ', $sources).')';
    }

    private function addCandidates(string $restriction, bool $phrasesOnly): void
    {
        $sql = ' FROM _cte_terms t CROSS JOIN '.IndexInfo::TABLE_NAME_TERMS_DOCUMENTS.' td ON td.term = t.id'.$restriction;
        $name = self::CTE_CANDIDATE_DOCUMENTS;

        if (!$this->queryParameters instanceof SearchParameters) {
            $this->searcher->addCTE(new Cte($name, ['token', 'document'], 'SELECT DISTINCT t.token, td.document'.$sql));

            return;
        }

        $limit = $this->engine->getConfiguration()->getMaxTotalHits();

        // Bound each term's index range before grouping common words. No term can
        // contribute a document beyond its first N distinct documents to a token's first N.
        $sql .= ' AND td.document <= COALESCE((SELECT DISTINCT document FROM '.IndexInfo::TABLE_NAME_TERMS_DOCUMENTS.' WHERE term = t.id'.$restriction
            .' ORDER BY document LIMIT 1 OFFSET '.($limit - 1).'), 9223372036854775807)';

        // Each phrase token has only one term, so its index range already enforces the limit
        if ($phrasesOnly && $limit > 0) {
            $this->searcher->addCTE(new Cte($name, ['document'], 'SELECT DISTINCT td.document'.$sql));

            return;
        }

        // Match the term ID and document order of the per-token IN lookup, including variants
        $ranked = 'SELECT t.token, td.document, ROW_NUMBER() OVER (PARTITION BY t.token ORDER BY MIN(td.term), td.document)'
            .$sql.' GROUP BY t.token, td.document';

        $this->searcher->addCTE(new Cte('_cte_ranked_documents', ['token', 'document', 'ordinal'], $ranked));
        $this->searcher->addCTE(new Cte($name, ['token', 'document'], 'SELECT token, document FROM _cte_ranked_documents WHERE ordinal <= '.$limit, [], true));
    }

    private function addPositions(string $restriction, bool $phrases): void
    {
        $columns = ['document', 'token', 'attribute', 'position', 'typos', 'exact_match'];
        $select = 'SELECT td.document, t.token, td.attribute, td.position, t.typos, t.exact_term AND t.folded = td.folded';

        if ($this->offsets) {
            $columns[] = 'start';
            $columns[] = 'end';

            $select .= ', td.start, td.end';
        }

        $join = ' CROSS JOIN '.IndexInfo::TABLE_NAME_TERMS_DOCUMENTS.' td INDEXED BY '.$this->engine->getIndexInfo()->getTermsDocumentsSearchIndexName().' ON td.term = t.id';

        $sql = $select.' FROM _cte_terms t'.$join.$restriction
            .' WHERE t.previous IS NULL AND td.document IN (SELECT document FROM '.self::CTE_CANDIDATE_DOCUMENTS.')';

        if ($phrases) {
            // Drive each indexed lookup from the preceding occurrence in the same attribute
            $sql .= ' UNION ALL '.$select.' FROM '.self::POSITIONS.' p CROSS JOIN _cte_terms t ON t.previous = p.token'
                .$join.' AND td.document = p.document AND td.attribute = p.attribute AND td.position = p.position + 1';
        }

        $this->searcher->addCTE(new Cte(self::POSITIONS, $columns, $sql));
    }

    /**
     * @param list<string> $conditions
     */
    private function termSelect(Token $token, array $conditions, bool $typos): string
    {
        $alias = $this->engine->getIndexInfo()->getAliasForTable(IndexInfo::TABLE_NAME_TERMS);
        $word = $this->searcher->bindQueryParameter($token->getTerm());
        $double = $this->engine->getConfiguration()->getTypoTolerance()->firstCharTypoCountsDouble() ? 'true' : 'false';
        $distance = $typos ? 'loupe_levensthein('.$alias.'.term, '.$word.', '.$double.')' : '0';

        // OR returns a matching term once even if multiple variants or a prefix matched
        return \sprintf(
            'SELECT %d, %d, %s.id, %s, %s.term = %s, NULL FROM '.IndexInfo::TABLE_NAME_TERMS.' %s WHERE (%s)',
            $token->getId(),
            $token->wasFolded(),
            $alias,
            $distance,
            $alias,
            $word,
            $alias,
            implode(') OR (', $conditions),
        );
    }
}
