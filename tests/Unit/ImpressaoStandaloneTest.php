<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Adapters\ImpressaoAdapter;
use sabbajohn\FiscalCore\Contracts\MunicipalDanfseRendererInterface;
use sabbajohn\FiscalCore\Renderers\NFSe\BelemMunicipalDanfseRenderer;
use Tests\Support\NFeEmissionFixture;

require_once __DIR__.'/../Support/NFeEmissionFixture.php';

final class ImpressaoStandaloneTest extends TestCase
{
    public static function contexts(): array
    {
        return [
            'sem cancelamento' => [[]],
            'array resposta invalida' => [['cancelada' => true, 'cancelamento' => ['response_xml' => '<invalid/>']]],
            'objeto evento processado' => [['cancelada' => true, 'cancelamento' => (object) ['processed_event_xml' => '<invalid/>']]],
            'array access' => [['cancelada' => true, 'cancelamento' => new \ArrayObject(['response_xml' => '<invalid/>'])]],
            'contexto sem estrutura' => [['cancelada' => true, 'cancelamento' => 'invalid']],
        ];
    }

    #[DataProvider('contexts')]
    public function test_impressao_real_funciona_sem_helper_laravel_e_preserva_marca_explicita(array $context): void
    {
        self::assertFalse(function_exists('data_get'), 'Esta prova exige bootstrap standalone.');
        // Envelope sintetico apenas para o renderer legado; nao e prova de autorizacao fiscal.
        $dom = new \DOMDocument;
        self::assertTrue($dom->loadXML(NFeEmissionFixture::xml()));
        $xml = '<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .$dom->saveXML($dom->documentElement)
            .'<protNFe versao="4.00"><infProt><tpAmb>2</tpAmb><verAplic>SYNTHETIC</verAplic><chNFe>'
            .NFeEmissionFixture::key().'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
            .'<nProt>135260000000001</nProt><cStat>100</cStat><xMotivo>SYNTHETIC</xMotivo></infProt></protNFe></nfeProc>';
        $pdf = (new ImpressaoAdapter)->gerarDanfe($xml, $context);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringEndsWith('%%EOF', rtrim($pdf));
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $matches);
        $text = '';
        foreach ($matches[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if (is_string($decoded)) {
                $text .= $decoded;
            }
        }
        self::assertNotSame('', $text);
        self::assertSame(($context['cancelada'] ?? false) === true, str_contains($text, 'CANCELADA'));
    }

    public function test_renderer_belem_implementa_contrato_e_gera_pdf_real_com_contexto(): void
    {
        $renderer = new BelemMunicipalDanfseRenderer;
        self::assertInstanceOf(MunicipalDanfseRendererInterface::class, $renderer);
        $xml = '<Nfse><InfNfse><Numero>123</Numero><CodigoVerificacao>SYNTHETIC</CodigoVerificacao></InfNfse></Nfse>';
        $pdf = $renderer->render($xml, ['synthetic' => true]);
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertStringEndsWith('%%EOF', rtrim($pdf));
    }
}
