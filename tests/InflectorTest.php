<?php

declare(strict_types=1);

namespace ZiraPHP\Orm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZiraPHP\Orm\Support\Inflector;

final class InflectorTest extends TestCase
{
    #[DataProvider('plurals')]
    public function testPlural(string $singular, string $plural): void
    {
        self::assertSame($plural, Inflector::plural($singular));
    }

    /** @return iterable<array{string, string}> */
    public static function plurals(): iterable
    {
        yield ['user', 'users'];
        yield ['category', 'categories'];
        yield ['day', 'days'];
        yield ['box', 'boxes'];
        yield ['match', 'matches'];
        yield ['bus', 'buses'];
        yield ['person', 'people'];
        yield ['blog_child', 'blog_children'];
        yield ['news', 'news'];
        yield ['sales_data', 'sales_data'];
    }

    #[DataProvider('snakes')]
    public function testSnake(string $value, string $snake): void
    {
        self::assertSame($snake, Inflector::snake($value));
    }

    /** @return iterable<array{string, string}> */
    public static function snakes(): iterable
    {
        yield ['User', 'user'];
        yield ['BlogPost', 'blog_post'];
        yield ['HTMLPage', 'html_page'];
        yield ['already_snake', 'already_snake'];
        yield ['kebab-case name', 'kebab_case_name'];
        yield ['OAuth2Token', 'o_auth2_token'];
    }

    public function testClassBasename(): void
    {
        self::assertSame('BlogPost', Inflector::classBasename('App\\Models\\BlogPost'));
        self::assertSame('Plain', Inflector::classBasename('Plain'));
    }
}
