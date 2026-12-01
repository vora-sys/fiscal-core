<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionRequest;

require_once __DIR__.'/NFeEmissionFixture.php';

final class NFeCorrectionFixture
{
    public static function request(string $issuer = '11222333000181', int $environment = 2, string $reason = 'Correcao cumulativa solicitada pelo cliente sintetico.', int $sequence = 1): NFeCorrectionRequest
    {
        return new NFeCorrectionRequest(NFeEmissionFixture::key($issuer), $environment, $sequence, '000000000000042',
            (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i:sP'), $reason);
    }

    public static function response(NFeCorrectionRequest $r, string $status = '135', string $batchStatus = '128'): string
    {
        return '<retEnvEvento xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.00"><idLote>'.$r->batchId.'</idLote>'
            .'<tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_TEST</verAplic><cOrgao>35</cOrgao><cStat>'.$batchStatus.'</cStat><xMotivo>Fixture sintetica</xMotivo>'
            .'<retEvento versao="1.00"><infEvento><tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_TEST</verAplic><cOrgao>35</cOrgao>'
            .'<cStat>'.$status.'</cStat><xMotivo>Fixture sintetica</xMotivo><chNFe>'.$r->accessKey.'</chNFe><tpEvento>110110</tpEvento>'
            .'<xEvento>Carta de Correcao registrada</xEvento><nSeqEvento>'.$r->sequence.'</nSeqEvento><dhRegEvento>'.$r->occurredAt.'</dhRegEvento><nProt>135260000000002</nProt>'
            .'</infEvento></retEvento></retEnvEvento>';
    }

    public static function soap(string $payload, string $soap = 'http://www.w3.org/2003/05/soap-envelope', string $header = ''): string
    {
        return '<s:Envelope xmlns:s="'.$soap.'">'.$header.'<s:Body><nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeRecepcaoEvento4">'
            .$payload.'</nfeResultMsg></s:Body></s:Envelope>';
    }
}
