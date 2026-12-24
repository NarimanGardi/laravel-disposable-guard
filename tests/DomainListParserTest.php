<?php

namespace NarimanGardi\DisposableGuard\Tests;

use NarimanGardi\DisposableGuard\DomainListParser;

class DomainListParserTest extends TestCase
{
    public function test_it_reads_one_domain_per_line(): void
    {
        $result = DomainListParser::parse("mailinator.com\nyopmail.com\n");

        $this->assertSame(['mailinator.com', 'yopmail.com'], $result['domains']);
        $this->assertSame(0, $result['skipped']);
    }

    public function test_it_ignores_blank_lines_comments_a_bom_and_windows_line_endings(): void
    {
        $result = DomainListParser::parse("\xEF\xBB\xBF# a comment\r\n\r\n  mailinator.com  \r\n\r\nyopmail.com");

        $this->assertSame(['mailinator.com', 'yopmail.com'], $result['domains']);
        $this->assertSame(0, $result['skipped']);
    }

    public function test_it_normalizes_and_deduplicates(): void
    {
        $result = DomainListParser::parse("Mailinator.COM\nmailinator.com.\nmailinator.com\n");

        $this->assertSame(['mailinator.com'], $result['domains']);
    }

    public function test_it_drops_and_counts_lines_that_are_not_domains(): void
    {
        $result = DomainListParser::parse(implode("\n", [
            'mailinator.com',
            '<!DOCTYPE html>',
            '<p>Not found</p>',
            'localhost',
            'has space.com',
            'user@example.com',
            '-leading.com',
            'trailing-.com',
            'double..dot.com',
            'https://example.com',
            str_repeat('a', 64).'.com',
            'ok-1.co.uk',
            'under_score.example.io',
            '0815.ru',
        ]));

        $this->assertSame(['mailinator.com', 'ok-1.co.uk', 'under_score.example.io', '0815.ru'], $result['domains']);
        $this->assertSame(10, $result['skipped']);
    }

    public function test_numeric_looking_domains_stay_strings(): void
    {
        $result = DomainListParser::parse("123.456\n");

        $this->assertSame(['123.456'], $result['domains']);
    }

    public function test_an_empty_download_yields_nothing(): void
    {
        $this->assertSame(['domains' => [], 'skipped' => 0], DomainListParser::parse(''));
    }
}
