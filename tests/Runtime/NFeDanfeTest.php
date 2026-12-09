<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeDanfe;
use sabbajohn\FiscalCore\Runtime\NFeDocumentXml;
use sabbajohn\FiscalCore\Runtime\NFeEmissionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeProcessedEmission;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use Tests\Support\NFeEmissionFixture as F;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class NFeDanfeTest extends TestCase
{
    private function source(string $issuer = '11222333000181', int $environment = 2, int $orientation = 1): NFeProcessedEmission
    {
        $file = \TestCertificateFile::create('DANFE synthetic', 'synthetic-only', $issuer);
        try {
            $xml = str_replace('<tpImp>1</tpImp>', '<tpImp>'.$orientation.'</tpImp>', F::xml($issuer, $environment));
            $prepared = (new NFeEmissionPreparer)->prepare(F::configuration($issuer, $environment), new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password'])), new DateTimeImmutable, $xml, F::key($issuer), '42', true);
        } finally {
            \TestCertificateFile::cleanup($file['path']);
        }
        $e = $prepared->expected;
        $body = '<retEnviNFe xmlns="'.NFeDocumentXml::NS.'" versao="4.00"><tpAmb>'.$environment.'</tpAmb><verAplic>SP_TEST</verAplic><cStat>104</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
            .'<protNFe versao="4.00"><infProt><tpAmb>'.$environment.'</tpAmb><verAplic>SP_TEST</verAplic><chNFe>'.$e->accessKey.'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto><nProt>135260000000001</nProt><digVal>'.$e->digestValue.'</digVal><cStat>100</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe></retEnviNFe>';

        return NFeProcessedEmission::fromSubmissionResponse($prepared, $body);
    }

    private function content(string $pdf): string
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);
        self::assertNotEmpty($matches[1]);
        $out = '';
        foreach ($matches[1] as $stream) {
            $data = @gzuncompress($stream);
            if (is_string($data)) {
                $out .= $data;
            }
        }
        self::assertNotSame('', $out);

        return mb_convert_encoding($out, 'UTF-8', 'ISO-8859-1');
    }

    private function xref(string $pdf): void
    {
        self::assertMatchesRegularExpression('/startxref\n(\d+)\n%%EOF/', $pdf);
        preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $m);
        self::assertSame('xref', substr($pdf, (int) $m[1], 4));
        preg_match('/xref\n0 (\d+)\n(.*?)trailer/s', substr($pdf, (int) $m[1]), $x);
        $lines = explode("\n", trim($x[2]));
        self::assertCount((int) $x[1], $lines);
        foreach (array_slice($lines, 1) as $i => $line) {
            self::assertSame(($i + 1).' 0 obj', substr($pdf, (int) substr($line, 0, 10), strlen(($i + 1).' 0 obj')));
        }
    }

    public function test_real_pdf_preserves_key_protocol_homologation_footer_and_valid_xref(): void
    {
        $source = $this->source();
        $out = NFeDanfe::fromProcessed($source, new DateTimeImmutable('2026-12-01T10:11:12-03:00'));
        self::assertStringStartsWith('%PDF-', $out->pdf());
        self::assertStringEndsWith('%%EOF', rtrim($out->pdf()));
        self::assertSame(hash('sha256', $out->pdf()), $out->sha256);
        self::assertSame($source->sha256, $out->sourceSha256);
        self::assertFalse($out->cancelled);
        self::assertStringContainsString('/CreationDate (D:20261201131112)', $out->pdf());
        $text = $this->content($out->pdf());
        self::assertStringContainsString('135260000000001', $text);
        self::assertStringContainsString(implode(' ', str_split(F::key(), 4)), $text);
        self::assertStringContainsString('SEM VALOR FISCAL', $text);
        self::assertStringContainsString('Impresso em 01/12/2026 as 10:11:12', $text);
        $this->xref($out->pdf());
        self::assertSame($source->sha256, hash('sha256', $source->xml()));
        self::assertStringNotContainsString('%PDF', json_encode($out));
        self::assertStringNotContainsString('<nfeProc', print_r($out, true));
        $this->expectException(RuntimeException::class);
        serialize($out);
    }

    public function test_frozen_instant_makes_pdf_independent_of_process_timezone_without_mutating_globals(): void
    {
        $source = $this->source();
        $date = new DateTimeImmutable('2026-12-01T10:11:12-03:00');
        $timezone = date_default_timezone_get();
        $environment = getenv();
        $globals = [$_ENV, $_SERVER];
        try {
            date_default_timezone_set('Pacific/Auckland');
            $a = NFeDanfe::fromProcessed($source, $date);
            self::assertSame('Pacific/Auckland', date_default_timezone_get());
            date_default_timezone_set('America/Los_Angeles');
            $b = NFeDanfe::fromProcessed($source, $date);
            self::assertSame('America/Los_Angeles', date_default_timezone_get());
            self::assertSame($a->pdf(), $b->pdf());
            self::assertSame($a->sha256, $b->sha256);
            self::assertNotSame($a->sha256, NFeDanfe::fromProcessed($source, $date->modify('+1 second'))->sha256);
            self::assertSame($environment, getenv());
            self::assertSame($globals, [$_ENV, $_SERVER]);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function test_cancelled_watermark_is_explicit_and_does_not_modify_authorized_xml(): void
    {
        $source = $this->source(environment: 1);
        $date = new DateTimeImmutable('2026-12-01T10:11:12-03:00');
        $a = NFeDanfe::fromProcessed($source, $date);
        $b = NFeDanfe::fromProcessed($source, $date, true);
        self::assertStringNotContainsString('NFe CANCELADA', $this->content($a->pdf()));
        self::assertStringContainsString('NFe CANCELADA', $this->content($b->pdf()));
        self::assertNotSame($a->sha256, $b->sha256);
        self::assertTrue($b->cancelled);
        self::assertSame($source->sha256, hash('sha256', $source->xml()));
    }

    public function test_same_renderer_process_keeps_a_b_a_documents_isolated_and_supports_landscape(): void
    {
        $a = $this->source();
        $b = $this->source('83188342000104', orientation: 2);
        $date = new DateTimeImmutable('2026-12-01T10:11:12-03:00');
        $a1 = NFeDanfe::fromProcessed($a, $date);
        $b1 = NFeDanfe::fromProcessed($b, $date);
        $a2 = NFeDanfe::fromProcessed($a, $date);
        self::assertSame($a1->pdf(), $a2->pdf());
        self::assertNotSame($a1->sha256, $b1->sha256);
        self::assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $b1->pdf());
        $this->xref($b1->pdf());
    }

    public function test_rejects_print_instant_that_cannot_preserve_pdf_metadata_width(): void
    {
        $source = $this->source();
        $this->expectException(RuntimeException::class);
        NFeDanfe::fromProcessed($source, new DateTimeImmutable('+10000-12-01T10:11:12+00:00'));
    }

    public function test_rejects_unsupported_print_orientation(): void
    {
        $source = $this->source(orientation: 3);
        $this->expectException(RuntimeException::class);
        NFeDanfe::fromProcessed($source, new DateTimeImmutable('2026-12-01T10:11:12-03:00'));
    }
}
