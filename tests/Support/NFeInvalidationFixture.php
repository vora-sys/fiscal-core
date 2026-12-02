<?php

declare(strict_types=1);

namespace Tests\Support;

use NFePHP\Common\UFList;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFeInvalidationRequest;
use sabbajohn\FiscalCore\Runtime\SecretValue;

final class NFeInvalidationFixture
{
    public static function request(int $model = 55, string $issuer = '11222333000181', int $environment = 2): NFeInvalidationRequest
    {
        return new NFeInvalidationRequest($issuer, 'SP', $environment, $model, 2026, 1, 42, 45,
            'Faixa sintetica sem documento & sem retransmissao.');
    }

    public static function configuration(int $model = 55, string $issuer = '11222333000181', int $environment = 2): NFeConfiguration
    {
        return new NFeConfiguration($issuer, 'EMITENTE SINTETICO', 'SP', $environment, $model, 'PL_010_V1.30', '4.00',
            $model === 65 ? new SecretValue('synthetic-csc-only') : null, $model === 65 ? '1' : null, $model === 65 ? '300' : null);
    }

    public static function response(NFeInvalidationRequest $r, string $status = '102', ?string $protocol = '135260000000001'): string
    {
        return '<retInutNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><infInut>'
            .'<tpAmb>'.$r->environment.'</tpAmb><verAplic>SP_SYNTHETIC</verAplic><cStat>'.$status.'</cStat><xMotivo>Resposta sintetica</xMotivo>'
            .'<cUF>'.UFList::getCodeByUF($r->uf).'</cUF><ano>'.substr((string) $r->year, -2).'</ano><CNPJ>'.$r->issuerDocument.'</CNPJ>'
            .'<mod>'.$r->model.'</mod><serie>'.$r->series.'</serie><nNFIni>'.$r->firstNumber.'</nNFIni><nNFFin>'.$r->lastNumber.'</nNFFin>'
            .'<dhRecbto>2026-12-01T10:00:00-03:00</dhRecbto>'.($protocol === null ? '' : '<nProt>'.$protocol.'</nProt>')
            .'</infInut></retInutNFe>';
    }

    public static function soap(string $payload, string $namespace = 'http://www.w3.org/2003/05/soap-envelope', string $header = ''): string
    {
        return '<s:Envelope xmlns:s="'.$namespace.'">'.$header.'<s:Body>'
            .'<nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeInutilizacao4">'.$payload.'</nfeResultMsg>'
            .'</s:Body></s:Envelope>';
    }
}
