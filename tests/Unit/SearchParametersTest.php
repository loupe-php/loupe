<?php

declare(strict_types=1);

namespace Loupe\Loupe\Tests\Unit;

use Loupe\Loupe\Exception\InvalidSearchParametersException;
use Loupe\Loupe\SearchParameters;
use PHPUnit\Framework\TestCase;

final class SearchParametersTest extends TestCase
{
    public function testHash(): void
    {
        $searchParameters = SearchParameters::create();

        $this->assertNotSame(
            $searchParameters->getHash(),
            $searchParameters->withPage(2)->getHash(),
        );
    }

    public function testImmutability(): void
    {
        $params = SearchParameters::create();
        $newParams = $params->withPage(2);

        $this->assertNotSame($params, $newParams);
        $this->assertNull($params->getPage());
        $this->assertSame(2, $newParams->getPage());
    }

    public function testMatchingStrategyDefaultsToAny(): void
    {
        $this->assertSame('any', SearchParameters::create()->getMatchingStrategy());
    }

    public function testMatchingStrategyFromArrayRejectsUnknownValue(): void
    {
        $this->expectException(InvalidSearchParametersException::class);
        $this->expectExceptionMessage('Invalid matching strategy "bogus"');

        SearchParameters::fromArray([
            'matchingStrategy' => 'bogus',
        ]);
    }

    public function testMaxHitsPerPage(): void
    {
        $this->expectException(InvalidSearchParametersException::class);
        $this->expectExceptionMessage('Cannot request more than 1000 documents per request, use pagination.');

        SearchParameters::create()->withHitsPerPage(2000);
    }

    public function testMaxValuesPerFacetDefaultsToHundred(): void
    {
        $this->assertSame(100, SearchParameters::create()->getMaxValuesPerFacet());
    }

    public function testToArrayAndFromArray(): void
    {
        $original = SearchParameters::create()
            ->withQuery('hello world')
            ->withPage(3)
            ->withHitsPerPage(50)
            ->withMatchingStrategy('all')
            ->withMaxValuesPerFacet(42)
            ->withRankingScoreThreshold(0.25)
            ->withFilter("status = 'active'")
            ->withAttributesToRetrieve(['title', 'author'])
            ->withAttributesToHighlight(['title'], '<strong>', '</strong>')
            ->withAttributesToSearchOn(['title'])
            ->withShowMatchesPosition(true)
            ->withShowRankingScore(true)
            ->withSort(['popularity:desc'])
        ;

        $array = $original->toArray();
        $reconstructed = SearchParameters::fromArray($array);

        $this->assertSame($original->toArray(), $reconstructed->toArray());
        $this->assertSame('all', $reconstructed->getMatchingStrategy());
        $this->assertSame(42, $reconstructed->getMaxValuesPerFacet());
    }

    public function testToStringAndFromString(): void
    {
        $params = SearchParameters::create()->withQuery('test');
        $json = $params->toString();

        $parsed = SearchParameters::fromString($json);

        $this->assertSame($params->toArray(), $parsed->toArray());
    }

    public function testWithMatchingStrategyRejectsUnknownValue(): void
    {
        $this->expectException(InvalidSearchParametersException::class);
        $this->expectExceptionMessage('Invalid matching strategy "bogus"');

        SearchParameters::create()->withMatchingStrategy('bogus');
    }

    public function testWithMaxValuesPerFacetRejectsZeroOrNegativeValues(): void
    {
        $this->expectException(InvalidSearchParametersException::class);
        $this->expectExceptionMessage('The max values per facet must be greater than zero.');

        SearchParameters::create()->withMaxValuesPerFacet(0);
    }
}
