<?php

declare(strict_types=1);

namespace Tests\Runtime;

use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NfseEventXml;
use sabbajohn\FiscalCore\Runtime\RuntimeException;

final class NfseEventXmlTest extends TestCase
{
    public function test_legacy_and_official_fields_preserve_the_textual_document_number(): void
    {
        $legacyKey = str_repeat('1', 50);
        $key = '355030822'.'AB222333000181'.str_repeat('1', 22).'AB9Z'.'5';
        $representation = '<emitRepres><indRepresentacao>3</indRepresentacao><CNPJ>AB222333000181</CNPJ></emitRepres>';
        foreach ([['1.01', $legacyKey, 'nDFe', ''], ['1.01', $legacyKey, 'nDFSe', ''], ['1.02', $key, 'nDFSe', $representation]] as [$version, $accessKey, $field, $group]) {
            $xml = $this->event($version, $accessKey, '<'.$field.'>0009876543210</'.$field.'>'.$group);
            $event = NfseEventXml::read($xml);
            self::assertSame('0009876543210', $event['numero_documento']);
            self::assertSame($accessKey, $event['chave_nfse']);
            self::assertSame(hash('sha256', $xml), $event['xml_sha256']);
            self::assertSame($group === '' ? null : ['tipo' => '3', 'documento' => 'AB222333000181'], $event['representacao']);
        }
    }

    public function test_conflicting_alias_or_wrong_request_identity_is_rejected(): void
    {
        $key = str_repeat('1', 50);
        $valid = $this->event('1.02', $key, '<nDFSe>000123</nDFSe>');
        foreach ([str_replace('</nDFSe>', '</nDFSe><nDFe>2</nDFe>', $valid), str_replace('<chNFSe>'.$key.'</chNFSe>', '<chNFSe>'.str_repeat('2', 50).'</chNFSe>', $valid)] as $invalid) {
            try {
                NfseEventXml::read($invalid);
                self::fail('Evento incompatível aceito.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Invalid national NFS-e event', $error->getMessage());
            }
        }
    }

    private function event(string $version, string $key, string $fields): string
    {
        return '<evento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="'.$version.'">'
            .'<infEvento Id="EVT'.$key.'101101001"><nSeqEvento>001</nSeqEvento>'.$fields
            .'<pedRegEvento versao="'.$version.'"><infPedReg Id="PRE'.$key.'101101">'
            .'<tpAmb>2</tpAmb><chNFSe>'.$key.'</chNFSe><e101101/>'
            .'</infPedReg></pedRegEvento></infEvento></evento>';
    }
}
