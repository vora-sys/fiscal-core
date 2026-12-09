<?php

namespace Tests\Unit\NFSe;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Helpers\NFSe\QrCodeGen;
use sabbajohn\FiscalCore\Renderers\NFSe\NacionalDanfseRenderer;
use sabbajohn\FiscalCore\Renderers\NFSe\XmlReader;

final class NacionalDanfseRendererTest extends TestCase
{
    public function test_render_gera_pdf_valido_com_layout_nacional(): void
    {
        $pdf = (new NacionalDanfseRenderer)->render($this->fixture('nfse_nacional_completa.xml'));
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('%%EOF', $pdf);
    }

    public function test_html_publico_inclui_identidade_qr_png_e_homologacao(): void
    {
        $xml = $this->fixture('nfse_nacional_completa.xml');
        $renderer = new NacionalDanfseRenderer;
        $html = $renderer->renderHtml($xml);
        $dados = $renderer->prepare((new XmlReader)->read($xml));
        self::assertStringContainsString('Documento Auxiliar da NFS-e', $html);
        self::assertStringContainsString('NFS-e SEM VALIDADE JURÍDICA', $html);
        self::assertStringContainsString('TRIBUTAÇÃO IBS / CBS', $html);
        self::assertStringContainsString('Tributos aproximados', $html);
        self::assertStringContainsString(htmlspecialchars($dados['identificacao']['chave']), $html);
        self::assertSame('https://www.nfse.gov.br/ConsultaPublica?tpc=1&chave='.$dados['identificacao']['chave'], $dados['url_consulta']);
        self::assertSame($dados['url_consulta'], QrCodeGen::url($dados['identificacao']['chave']));
        preg_match('/<img src="data:image\/png;base64,([A-Za-z0-9+\/=]+)" alt="QR Code">/', $html, $matches);
        self::assertNotEmpty($matches);
        $png = base64_decode($matches[1], true);
        self::assertNotFalse($png);
        self::assertSame("\x89PNG\r\n\x1a\n", substr($png, 0, 8));
        $size = getimagesizefromstring($png);
        self::assertNotFalse($size);
        self::assertSame([188, 188], [$size[0], $size[1]]);
    }

    public function test_html_publico_preserva_ordem_dos_blocos_e_totais_do_layout_atual(): void
    {
        $html = (new NacionalDanfseRenderer)->renderHtml($this->fixture('nfse_nacional_completa.xml'));
        self::assertStringContainsString('size: A4', $html);
        self::assertStringContainsString('width:207mm', $html);
        self::assertStringContainsString('DANFSe v2.0', $html);
        self::assertStringContainsString('A autenticidade desta NFS-e pode ser verificada', $html);
        $dom = new DOMDocument;
        self::assertTrue($dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $nodes = (new DOMXPath($dom))->query('//*[contains(concat(" ", normalize-space(@class), " "), " section-title ")]');
        self::assertNotFalse($nodes);
        $titles = [];
        foreach ($nodes as $node) {
            $titles[] = trim($node->textContent);
        }
        self::assertSame(['PRESTADOR / FORNECEDOR', 'TOMADOR / ADQUIRENTE', 'DESTINATÁRIO DA OPERAÇÃO', 'INTERMEDIÁRIO DA OPERAÇÃO', 'SERVIÇO PRESTADO', 'TRIBUTAÇÃO MUNICIPAL (ISSQN)', 'TRIBUTAÇÃO FEDERAL (EXCETO CBS)', 'TRIBUTAÇÃO IBS / CBS', 'VALOR TOTAL DA NFS-E'], $titles);
        foreach (['Total de Retenções (ISSQN / Federais)', 'Valor Total Apurado - IBS', 'Valor Total Apurado - CBS', 'VALOR LÍQUIDO DA NFS-e + IBS/CBS', 'INFORMAÇÕES COMPLEMENTARES'] as $label) {
            self::assertStringContainsString($label, $html);
        }
    }

    public function test_html_publico_suprime_blocos_opcionais_ausentes(): void
    {
        $html = (new NacionalDanfseRenderer)->renderHtml($this->fixture('nfse_nacional_minima.xml'));
        self::assertStringNotContainsString('section-title">DESTINATÁRIO DA OPERAÇÃO</div>', $html);
        self::assertStringContainsString('DESTINATÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e', $html);
        self::assertStringNotContainsString('section-title">INTERMEDIÁRIO DA OPERAÇÃO</div>', $html);
        self::assertStringContainsString('INTERMEDIÁRIO DA OPERAÇÃO NÃO IDENTIFICADO NA NFS-e', $html);
        self::assertStringContainsString('TOMADOR / ADQUIRENTE', $html);
    }

    public function test_estado_atual_vem_de_contexto_explicito_sem_inventar_evento_no_xml_assinado(): void
    {
        $renderer = new NacionalDanfseRenderer;
        $xml = $this->fixture('nfse_nacional_minima.xml');
        $injetado = str_replace('</infNFSe>', '<dhCanc>2026-06-08T15:00:00-03:00</dhCanc></infNFSe>', $xml);
        self::assertStringNotContainsString('<div class="watermark cancelada">', $renderer->renderHtml($injetado));
        self::assertStringContainsString('<div class="watermark cancelada">CANCELADA</div>', $renderer->renderHtml($xml, ['danfse' => ['cancelada' => true]]));
        self::assertStringContainsString('<div class="watermark substituida">SUBSTITUÍDA</div>', $renderer->renderHtml($xml, ['danfse' => ['substituida' => true]]));
    }

    private function fixture(string $name): string
    {
        $contents = file_get_contents(dirname(__DIR__, 2).'/Fixtures/'.$name);
        self::assertNotFalse($contents);

        return $contents;
    }
}
