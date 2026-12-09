<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Keys;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeCancellationClient;
use sabbajohn\FiscalCore\Runtime\NFeCancellationInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCancellationPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCancellationRequest;
use sabbajohn\FiscalCore\Runtime\NFeCancellationState;
use sabbajohn\FiscalCore\Runtime\NFeCancellationXml;
use sabbajohn\FiscalCore\Runtime\NFeConfiguration;
use sabbajohn\FiscalCore\Runtime\NFePreparedCancellation;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeCancellationFixture as F;
use Tests\Support\NFeEmissionFixture as E;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeCancellationFixture.php';

final class NFeCancellationTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    public function test_request_is_explicit_bounded_and_redacted_and_never_accepts_other_event_or_model(): void
    {
        $r = F::request();
        $base = [$r->accessKey, 2, $r->authorizationProtocol, $r->batchId, $r->occurredAt, $r->justification];
        foreach ([
            [0, substr($r->accessKey, 0, -1).($r->accessKey[43] === '0' ? '1' : '0')],
            [0, Keys::build(35, 26, 11, '11222333000181', 65, 1, 42, 1, '87654321')],
            [0, str_repeat('0', 44)], [1, 0], [2, str_repeat('0', 15)], [2, '135'], [2, str_repeat('1', 16)],
            [3, ''], [3, str_repeat('1', 16)], [4, "2026-11-30T10:00:00-03:00\0"], [4, '2026-02-30T10:00:00-03:00'],
            [4, '2026-11-30T10:00:00'], [4, '2026-11-30T10:00:00Z'], [5, str_repeat('a', 14)], [5, str_repeat('a', 256)],
            [5, ' Motivo com espaco nas bordas '], [5, "Motivo com\ncontrole indevido"], [5, 'Motivo <xml> indevido'],
        ] as [$field, $value]) {
            $args = $base;
            $args[$field] = $value;
            try {
                new NFeCancellationRequest(...$args);
                self::fail('Invalid request accepted: '.$field);
            } catch (RuntimeException $e) {
                self::assertSame('Invalid explicit NFe cancellation request.', $e->getMessage());
            }
        }
        foreach (['../PL_010_V1.30', 'PL_010', 'PL_999_V9'] as $schema) {
            try {
                new NFeCancellationInterpreter($schema);
                self::fail('Unsupported schema accepted');
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString($schema, $e->getMessage());
            }
        }
        self::assertSame('ID110111'.$r->accessKey.'01', $r->eventId());
        foreach ([json_encode($r), print_r($r, true)] as $debug) {
            self::assertStringNotContainsString($r->accessKey, $debug);
            self::assertStringNotContainsString($r->justification, $debug);
            self::assertStringNotContainsString($r->authorizationProtocol, $debug);
        }
        $this->expectException(RuntimeException::class);
        serialize($r);
    }

    public function test_offline_preparation_signs_and_restores_exact_event_and_batch_with_escaped_reason(): void
    {
        $environment = getenv();
        $r = F::request(reason: 'Cancelamento por decisão & conferência do cliente.');
        $m = $this->material();
        $prepared = $this->prepare($m, $r);
        self::assertSame($r, $prepared->expected);
        self::assertStringContainsString('<xJust>Cancelamento por decisão &amp; conferência do cliente.</xJust>', $prepared->signedXml());
        self::assertStringContainsString('<dhEvento>'.$r->occurredAt.'</dhEvento>', $prepared->signedXml());
        self::assertStringContainsString('<nSeqEvento>1</nSeqEvento>', $prepared->signedXml());
        self::assertSame('<envEvento xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.00"><idLote>'.$r->batchId.'</idLote>'.$prepared->signedXml().'</envEvento>', $prepared->requestXml());
        self::assertSame(hash('sha256', $prepared->signedXml()), $prepared->xmlHash);
        self::assertSame(hash('sha256', $prepared->requestXml()), $prepared->requestHash);
        $again = NFePreparedCancellation::restore(E::configuration(), $prepared->signedXml(), $r);
        self::assertSame($prepared->requestHash, $again->requestHash);
        self::assertSame($prepared->signerFingerprint, $again->signerFingerprint);
        // Reparse the actual wrapped event; inherited namespaces cannot invalidate its signed digest.
        $batch = NFeCancellationXml::load($prepared->requestXml(), 'envEvento', NFeCancellationXml::MAX_REQUEST_BYTES);
        $event = $batch->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'evento')->item(0);
        $original = NFeCancellationXml::load($prepared->signedXml(), 'evento', NFeCancellationXml::MAX_REQUEST_BYTES);
        $ns = 'http://www.portalfiscal.inf.br/nfe';
        $ds = 'http://www.w3.org/2000/09/xmldsig#';
        self::assertSame($original->getElementsByTagNameNS($ns, 'infEvento')->item(0)->C14N(false, false), $event->getElementsByTagNameNS($ns, 'infEvento')->item(0)->C14N(false, false));
        self::assertSame($original->getElementsByTagNameNS($ds, 'SignedInfo')->item(0)->C14N(false, false), $event->getElementsByTagNameNS($ds, 'SignedInfo')->item(0)->C14N(false, false));
        self::assertSame($environment, getenv());
        self::assertStringNotContainsString('<evento', print_r($prepared, true));
        self::assertStringNotContainsString($r->justification, json_encode($prepared));
        $this->expectException(RuntimeException::class);
        serialize($prepared);
    }

    public function test_justification_character_boundaries_and_seventeen_digit_original_protocol_are_preserved(): void
    {
        $m = $this->material();
        foreach ([str_repeat('a', 15), str_repeat('á', 255)] as $reason) {
            $base = F::request();
            $r = new NFeCancellationRequest($base->accessKey, 2, '13526000000000001', $base->batchId, $base->occurredAt, $reason);
            $p = $this->prepare($m, $r);
            $dom = NFeCancellationXml::load($p->signedXml(), 'evento', NFeCancellationXml::MAX_REQUEST_BYTES);
            self::assertSame($reason, $dom->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'xJust')->item(0)->textContent);
            self::assertSame('13526000000000001', $dom->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'nProt')->item(0)->textContent);
            self::assertSame(hash('sha256', $p->requestXml()), $p->requestHash);
        }
    }

    public function test_restore_rejects_changed_facts_wrapping_entities_foreign_namespaces_and_signature_contract(): void
    {
        $r = F::request();
        $xml = $this->prepare($this->material(), $r)->signedXml();
        $signatureStart = strpos($xml, '<Signature');
        self::assertNotFalse($signatureStart);
        foreach ([
            str_replace($r->justification, 'Outra justificativa de cancelamento.', $xml),
            str_replace($r->authorizationProtocol, '135260000000099', $xml),
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml),
            str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $xml),
            str_replace('<tpEvento>110111</tpEvento>', '<tpEvento>110110</tpEvento>', $xml),
            str_replace('Reference URI="#'.$r->eventId().'"', 'Reference URI="#other"', $xml),
            preg_replace('~<SignatureValue>.*?</SignatureValue>~s', '<SignatureValue>'.base64_encode(str_repeat('x', 256)).'</SignatureValue>', $xml),
            str_replace('rsa-sha1', 'rsa-sha256', $xml), str_replace('REC-xml-c14n-20010315', 'xml-exc-c14n#', $xml),
            str_replace('</evento>', substr($xml, $signatureStart, strpos($xml, '</evento>') - $signatureStart).'</evento>', $xml),
            str_replace('<evento ', '<x:evento xmlns:x="http://www.portalfiscal.inf.br/nfe" ', str_replace('</evento>', '</x:evento>', $xml)),
            '<!DOCTYPE evento [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$xml,
            '<?xml version="1.0"?>'.$xml, '<?unsafe instruction?>'.$xml, str_repeat('x', NFeCancellationXml::MAX_REQUEST_BYTES + 1),
            ' '.$xml, str_replace('http://www.portalfiscal.inf.br/nfe', 'urn:other', $xml),
        ] as $bad) {
            try {
                NFePreparedCancellation::restore(E::configuration(), $bad, $r);
                self::fail('Modified request accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        self::assertSame(hash('sha256', $xml), NFePreparedCancellation::restore(E::configuration(), $xml, $r)->xmlHash);
    }

    public function test_even_matching_changed_request_cannot_bypass_original_cryptographic_digest(): void
    {
        $r = F::request();
        $xml = $this->prepare($this->material(), $r)->signedXml();
        $other = new NFeCancellationRequest($r->accessKey, 2, $r->authorizationProtocol, $r->batchId, $r->occurredAt, 'Motivo alterado depois da assinatura.');
        try {
            NFePreparedCancellation::restore(E::configuration(), str_replace($r->justification, $other->justification, $xml), $other);
            self::fail('Tampered signed content accepted');
        } catch (RuntimeException $e) {
            self::assertSame('Cancellation signature digest mismatch.', $e->getMessage());
        }
    }

    public function test_alphanumeric_identity_is_preserved_but_installed_numeric_event_id_schema_fails_closed(): void
    {
        $issuer = 'AB12CD34000199';
        $r = F::request($issuer);
        self::assertStringContainsString($issuer, $r->accessKey);
        self::assertStringContainsString($issuer, $r->eventId());
        // The installed key/CNPJ types accept letters; the event Id still requires ID[0-9]{52}.
        // Do not widen or bypass that schema to advertise unverified preparation support.
        try {
            $this->prepare($this->material(), $r, $issuer);
            self::fail('Unsupported installed event Id contract accepted');
        } catch (RuntimeException $e) {
            self::assertSame('Cancellation XML schema validation failed.', $e->getMessage());
        }
        $i = new NFeCancellationInterpreter('PL_010_V1.30');
        self::assertSame(NFeCancellationState::Registered, $i->interpret(F::response($r), $r)->state);
        self::assertSame(NFeCancellationState::Unknown, $i->interpret(F::response($r), F::request())->state);
    }

    public function test_cancellation_registration_135_and_155_require_full_exact_identity_and_protocol(): void
    {
        $r = F::request();
        $interpreter = new NFeCancellationInterpreter('PL_010_V1.30');
        foreach (['135', '155'] as $status) {
            $result = $interpreter->interpret(F::response($r, $status), $r);
            self::assertSame(NFeCancellationState::Registered, $result->state);
            self::assertFalse($result->requiresReconciliation());
            self::assertSame('135260000000002', $result->protocol);
            self::assertSame($r->occurredAt, $result->registeredAt);
            self::assertSame($status === '155' ? 'cancellation_registered_late' : 'cancellation_registered', $result->reason);
        }
        $result = $interpreter->interpret(str_replace('135260000000002', '13526000000000002', F::response($r)), $r);
        self::assertSame(NFeCancellationState::Registered, $result->state);
        self::assertSame('13526000000000002', $result->protocol);
        self::assertStringNotContainsString($result->protocol, json_encode($result));
    }

    public function test_request_rejection_is_not_document_rejection_and_duplicate_unlinked_or_batch_success_do_not_confirm(): void
    {
        $r = F::request();
        $i = new NFeCancellationInterpreter('PL_010_V1.30');
        foreach (['222', '501', '580', '594'] as $status) {
            $result = $i->interpret(F::response($r, $status), $r);
            self::assertSame(NFeCancellationState::Rejected, $result->state);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->protocol);
            self::assertSame('cancellation_request_rejected', $result->reason);
        }
        foreach (['136', '573', '100', '150', '101', '999', '9999'] as $status) {
            $result = $i->interpret(F::response($r, $status), $r);
            self::assertSame(NFeCancellationState::Unknown, $result->state);
            self::assertTrue($result->requiresReconciliation());
            self::assertNull($result->protocol);
        }
        $xml = F::response($r);
        $begin = strpos($xml, '<retEvento ');
        $empty = substr($xml, 0, $begin).'</retEnvEvento>';
        self::assertSame(NFeCancellationState::Unknown, $i->interpret($empty, $r)->state);
        self::assertSame(NFeCancellationState::Unknown, $i->interpret(F::response($r, '135', '103'), $r)->state);
    }

    public function test_response_identity_protocol_schema_and_tree_attacks_never_register_another_event(): void
    {
        $r = F::request();
        $xml = F::response($r);
        $event = substr($xml, strpos($xml, '<retEvento '), strpos($xml, '</retEnvEvento>') - strpos($xml, '<retEvento '));
        $i = new NFeCancellationInterpreter('PL_010_V1.30');
        foreach ([
            str_replace('<idLote>'.$r->batchId.'</idLote>', '<idLote>42</idLote>', $xml),
            str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', $xml), str_replace('<cOrgao>35</cOrgao>', '<cOrgao>41</cOrgao>', $xml),
            str_replace($r->accessKey, E::key('11444777000161'), $xml), str_replace('<tpEvento>110111</tpEvento>', '<tpEvento>110110</tpEvento>', $xml),
            str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $xml),
            str_replace('<nProt>135260000000002</nProt>', '', $xml), str_replace('135260000000002', '000000000000000', $xml),
            str_replace('<infEvento>', '<infEvento Id="ID135260000000099">', $xml),
            str_replace('<chNFe>'.$r->accessKey.'</chNFe>', '', $xml),
            str_replace('</retEnvEvento>', $event.'</retEnvEvento>', $xml),
            str_replace('<retEnvEvento ', '<other ', str_replace('</retEnvEvento>', '</other>', $xml)),
            str_replace('http://www.portalfiscal.inf.br/nfe', 'urn:other', $xml),
            '<!DOCTYPE retEnvEvento [<!ENTITY x SYSTEM "file:///etc/passwd">]>'.$xml,
            '<?unsafe instruction?>'.$xml, str_repeat(' ', NFeCancellationInterpreter::MAX_BYTES + 1).$xml,
            str_replace('<xMotivo>Fixture sintetica</xMotivo>', '<xMotivo><cStat>135</cStat></xMotivo>', $xml),
            str_replace($r->occurredAt, '2026-02-30T10:00:00-03:00', $xml),
            str_replace('<retEvento ', '<shadow><retEvento ', str_replace('</retEvento>', '</retEvento></shadow>', $xml)),
            str_repeat('<n>', 34).$xml.str_repeat('</n>', 34),
            str_replace('<xMotivo>Fixture sintetica</xMotivo>', '<xMotivo>'.str_repeat('a<b/>', 8200).'</xMotivo>', $xml),
            "\xff".$xml, $xml."\0", '<html>HTTP200</html>',
        ] as $bad) {
            self::assertSame(NFeCancellationState::Unknown, $i->interpret($bad, $r)->state);
        }
        self::assertSame(NFeCancellationState::Registered, $i->interpret($xml, $r)->state);
    }

    public function test_soap_selects_only_exact_service_body_and_ignores_shadow_event_in_header(): void
    {
        $r = F::request();
        $xml = F::response($r);
        $i = new NFeCancellationInterpreter('PL_010_V1.30');
        foreach (['http://www.w3.org/2003/05/soap-envelope', 'http://schemas.xmlsoap.org/soap/envelope/'] as $ns) {
            $soap = F::soap($xml, $ns, '<s:Header>'.F::response(F::request('11444777000161')).'</s:Header>');
            self::assertSame(NFeCancellationState::Registered, $i->interpret($soap, $r)->state);
        }
        $soap = F::soap($xml);
        foreach ([
            str_replace('NFeRecepcaoEvento4', 'NFeConsultaProtocolo4', $soap),
            str_replace('</s:Envelope>', '<s:Body/></s:Envelope>', $soap),
            str_replace('</nfeResultMsg>', $xml.'</nfeResultMsg>', $soap),
            str_replace('<s:Body>', '<s:Header/><s:Header/><s:Body>', $soap),
            str_replace('</s:Body>', '</s:Body><s:Header/>', $soap),
            F::soap('<s:Fault/>'), str_replace('http://www.w3.org/2003/05/soap-envelope', 'urn:other', $soap),
        ] as $bad) {
            self::assertSame(NFeCancellationState::Unknown, $i->interpret($bad, $r)->state);
        }
    }

    public function test_real_tools_guard_precedes_exact_soap_once_and_keeps_raw_observation_private(): void
    {
        $m = $this->material();
        $p = $this->prepare($m, F::request());
        $raw = "\n".str_replace('><', ">\n<", F::response($p->expected));
        $order = [];
        $factory = new CancellationTestTransportFactory(function (Certificate $cert) use ($p, $raw, &$order): SoapInterface {
            $order[] = 'bootstrap';
            self::assertSame($p->signerFingerprint, openssl_x509_fingerprint((string) $cert->publicKey, 'sha256'));
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $parameters, $namespaces, $body) use ($p, $raw, &$order): string {
                $order[] = 'soap';
                self::assertSame(['bootstrap', 'guard', 'soap'], $order);
                self::assertSame('nfeRecepcaoEvento', $method);
                self::assertSame(SOAP_1_2, $version);
                self::assertSame($p->requestXml(), $parameters['nfeDadosMsg']);
                self::assertSame($p->requestHash, hash('sha256', $parameters['nfeDadosMsg']));
                self::assertSame('<nfeDadosMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeRecepcaoEvento4">'.$p->requestXml().'</nfeDadosMsg>', $body);

                return $raw;
            });

            return $soap;
        });
        $result = (new NFeCancellationClient(new NFeRuntime($factory)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p,
            static function (string $hash) use ($p, &$order): void {
                self::assertSame($p->requestHash, $hash);
                $order[] = 'guard';
            });
        self::assertSame(NFeCancellationState::Registered, $result->result->state);
        self::assertSame($raw, $result->responseXml());
        self::assertSame(hash('sha256', $raw), $result->responseHash);
        self::assertSame(strlen($raw), $result->responseBytes);
        self::assertStringNotContainsString('<retEnvEvento', print_r($result, true));
        self::assertStringNotContainsString($p->expected->accessKey, json_encode($result));
        self::assertDirectoryDoesNotExist($factory->directories[0]);
        $this->expectException(RuntimeException::class);
        serialize($result);
    }

    public function test_guard_refusal_propagates_exactly_without_soap_or_transport_outcome_and_cleans_directory(): void
    {
        $m = $this->material();
        $p = $this->prepare($m, F::request());
        $factory = new CancellationTestTransportFactory(function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::never())->method('send');

            return $soap;
        });
        $veto = new \LogicException('current_origin_or_nonce_revoked');
        try {
            (new NFeCancellationClient(new NFeRuntime($factory)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p,
                static function () use ($veto): void {
                    throw $veto;
                });
            self::fail('Guard failure swallowed');
        } catch (\LogicException $e) {
            self::assertSame($veto, $e);
        }
        self::assertDirectoryDoesNotExist($factory->directories[0]);
    }

    public function test_transport_failure_is_unknown_without_retry_and_persistent_client_isolates_a_b_a(): void
    {
        $a = $this->material();
        $b = $this->material('11444777000161');
        $seen = [];
        $guards = [];
        $factory = new CancellationTestTransportFactory(static function (): SoapInterface {
            throw new \LogicException;
        });
        $client = new NFeCancellationClient(new NFeRuntime($factory));
        $env = getenv();
        foreach ([['11222333000181', 2, $a, true], ['11444777000161', 1, $b, false], ['11222333000181', 2, $a, false]] as [$issuer, $environment, $m, $fail]) {
            $p = $this->prepare($m, F::request($issuer, $environment), $issuer);
            $factory->callback = function (Certificate $cert) use ($issuer, $p, $fail, &$seen): SoapInterface {
                self::assertSame($issuer, $cert->getCnpj());
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturnCallback(static function () use ($issuer, $p, $fail, &$seen): string {
                    $seen[] = $issuer;
                    if ($fail) {
                        throw new \LogicException('private-password-and-provider-url');
                    }

                    return F::response($p->expected);
                });

                return $soap;
            };
            $r = $client->transmit(E::configuration($issuer, $environment), $m, new DateTimeImmutable, $p,
                static function () use ($issuer, &$guards): void {
                    $guards[] = $issuer;
                });
            self::assertSame($fail ? NFeCancellationState::Unknown : NFeCancellationState::Registered, $r->result->state);
            if ($fail) {
                self::assertSame('cancellation_transport_outcome_unknown', $r->result->reason);
                self::assertNull($r->responseXml());
                self::assertNull($r->responseBytes);
                self::assertStringNotContainsString('private-password', json_encode($r));
            }
        }
        self::assertSame(['11222333000181', '11444777000161', '11222333000181'], $seen);
        self::assertSame($seen, $guards);
        self::assertSame($env, getenv());
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $d) {
            self::assertDirectoryDoesNotExist($d);
        }
    }

    public function test_configuration_and_signer_mismatch_fail_before_factory_guard_or_soap(): void
    {
        $m = $this->material();
        $other = $this->material();
        $p = $this->prepare($m, F::request());
        $factory = new CancellationTestTransportFactory(static function (): SoapInterface {
            self::fail('Transport created');
        });
        $client = new NFeCancellationClient(new NFeRuntime($factory));
        foreach ([[E::configuration(), $other], [E::configuration('11444777000161'), $m], [E::configuration(environment: 1), $m],
            [new NFeConfiguration('11222333000181', 'OUTRO NOME', 'SP', 2, 55, 'PL_010_V1.30', '4.00'), $m],
            [new NFeConfiguration('11222333000181', 'EMPRESA SINTETICA', 'SP', 2, 55, 'PL_010_V1.21', '4.00'), $m]] as [$config, $material]) {
            try {
                $client->transmit($config, $material, new DateTimeImmutable, $p, static function (): void {
                    self::fail('Guard called');
                });
                self::fail('Mismatch accepted');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
        self::assertSame([], $factory->directories);
    }

    public function test_direct_tools_cannot_repeat_cancellation_or_change_context_or_contingency(): void
    {
        $m = $this->material();
        $p = $this->prepare($m, F::request());
        $guards = 0;
        foreach (['repeat', 'veto', 'context', 'contingency'] as $mode) {
            $factory = new CancellationTestTransportFactory(function () use ($mode, $p): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects($mode === 'repeat' ? self::once() : self::never())->method('send')->willReturn(F::response($p->expected));

                return $soap;
            });
            (new NFeRuntime($factory))->execute(E::configuration(), $m, new DateTimeImmutable, function (OperationTools $tools) use ($mode, $p, &$guards): void {
                if ($mode === 'context') {
                    $tools->config->cnpj = '11444777000161';
                }
                if ($mode === 'contingency') {
                    $tools->contingency->activate('SP', 'Motivo de contingencia sintetica.', 'SVCAN');
                }
                $guard = static function () use ($mode, &$guards): void {
                    if ($mode === 'veto') {
                        throw new \LogicException('veto');
                    }
                    $guards++;
                };
                try {
                    $tools->cancelPrepared($p, $guard);
                } catch (\LogicException|RuntimeException $e) {
                    self::assertNotSame('repeat', $mode);
                }
                try {
                    $tools->cancelPrepared($p, $guard);
                    self::fail('Repeated operation accepted');
                } catch (RuntimeException $e) {
                    self::assertSame('Prepared cancellation already attempted in this operation.', $e->getMessage());
                }
            });
            self::assertDirectoryDoesNotExist($factory->directories[0]);
        }
        self::assertSame(1, $guards);
    }

    public function test_client_does_not_normalize_oversized_whitespace_or_treat_http_success_as_registration(): void
    {
        $m = $this->material();
        $p = $this->prepare($m, F::request());
        $valid = F::response($p->expected);
        $atLimit = str_repeat(' ', NFeCancellationInterpreter::MAX_BYTES - strlen($valid)).$valid;
        foreach ([$atLimit, '<html>HTTP200</html>', str_repeat('x', NFeCancellationInterpreter::MAX_BYTES + 1), str_repeat(' ', NFeCancellationInterpreter::MAX_BYTES + 1).$valid] as $raw) {
            $factory = new CancellationTestTransportFactory(function () use ($raw): SoapInterface {
                $soap = $this->createMock(SoapInterface::class);
                $soap->expects(self::once())->method('send')->willReturn($raw);

                return $soap;
            });
            $r = (new NFeCancellationClient(new NFeRuntime($factory)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p, static function (): void {});
            self::assertSame($raw === $atLimit ? NFeCancellationState::Registered : NFeCancellationState::Unknown, $r->result->state);
            self::assertSame(hash('sha256', $raw), $r->responseHash);
            self::assertSame(strlen($raw), $r->responseBytes);
            self::assertSame(strlen($raw) <= NFeCancellationInterpreter::MAX_BYTES ? $raw : null, $r->responseXml());
            self::assertDirectoryDoesNotExist($factory->directories[0]);
        }
    }

    private function material(string $issuer = '11222333000181'): PfxMaterial
    {
        $file = \TestCertificateFile::create('Synthetic cancellation', 'synthetic-password', $issuer);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function prepare(PfxMaterial $m, NFeCancellationRequest $r, string $issuer = '11222333000181'): NFePreparedCancellation
    {
        return (new NFeCancellationPreparer)->prepare(E::configuration($issuer, $r->environment), $m, new DateTimeImmutable, $r);
    }
}

final class CancellationTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public function __construct(public \Closure $callback) {}

    public function create(Certificate $certificate, string $temporaryDirectory): SoapInterface
    {
        $this->directories[] = $temporaryDirectory;

        return ($this->callback)($certificate);
    }
}
