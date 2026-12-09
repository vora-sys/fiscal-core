<?php

declare(strict_types=1);

namespace Tests\Runtime;

use DateTimeImmutable;
use NFePHP\Common\Certificate;
use NFePHP\Common\Keys;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeCancellationPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCancellationXml;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionClient;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionInterpreter;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionObservation;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionPreparer;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionRequest;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionState;
use sabbajohn\FiscalCore\Runtime\NFeCorrectionXml;
use sabbajohn\FiscalCore\Runtime\NFePreparedCancellation;
use sabbajohn\FiscalCore\Runtime\NFePreparedCorrection;
use sabbajohn\FiscalCore\Runtime\NFeRuntime;
use sabbajohn\FiscalCore\Runtime\OperationTools;
use sabbajohn\FiscalCore\Runtime\PfxMaterial;
use sabbajohn\FiscalCore\Runtime\RuntimeException;
use sabbajohn\FiscalCore\Runtime\SecretValue;
use sabbajohn\FiscalCore\Runtime\SoapTransportFactory;
use Tests\Support\NFeCancellationFixture as C;
use Tests\Support\NFeCorrectionFixture as F;
use Tests\Support\NFeEmissionFixture as E;

require_once __DIR__.'/../Support/TestCertificateFile.php';
require_once __DIR__.'/../Support/NFeCorrectionFixture.php';
require_once __DIR__.'/../Support/NFeCancellationFixture.php';

final class NFeCorrectionTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            \TestCertificateFile::cleanup($file);
        }
    }

    private function material(string $issuer = '11222333000181'): PfxMaterial
    {
        $file = \TestCertificateFile::create('Synthetic correction', 'synthetic-password', $issuer);
        $this->files[] = $file['path'];

        return new PfxMaterial(new SecretValue(file_get_contents($file['path'])), new SecretValue($file['password']));
    }

    private function prepare(PfxMaterial $m, NFeCorrectionRequest $r, string $issuer = '11222333000181'): NFePreparedCorrection
    {
        return (new NFeCorrectionPreparer)->prepare(E::configuration($issuer, $r->environment), $m, new DateTimeImmutable, $r);
    }

    private function deny(\Closure $f): void
    {
        try {
            $f();
            self::fail('Invalid correction contract accepted');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }
    }

    public function test_sequence_model_time_key_and_text_are_explicit_bounded_and_private(): void
    {
        $r = F::request(sequence: 20);
        self::assertSame('ID110110'.$r->accessKey.'20', $r->eventId());
        $base = [$r->accessKey, 2, $r->sequence, $r->batchId, $r->occurredAt, $r->correction];
        foreach ([[0, str_repeat('0', 44)], [0, Keys::build(35, 26, 11, '11222333000181', 65, 1, 42, 1, '87654321')],
            [1, 0], [2, 0], [2, 21], [3, ''], [3, str_repeat('1', 16)], [4, '2026-02-30T10:00:00-03:00'], [4, '2026-12-01T10:00:00Z'],
            [5, str_repeat('á', 14)], [5, str_repeat('á', 1001)], [5, "Correcao com\ncontrole"], [5, ' Correcao com espaco indevido ']] as [$k,$v]) {
            $args = $base;
            $args[$k] = $v;
            $this->deny(fn () => new NFeCorrectionRequest(...$args));
        }
        foreach ([json_encode($r), print_r($r, true)] as $debug) {
            self::assertStringNotContainsString($r->accessKey, $debug);
            self::assertStringNotContainsString($r->correction, $debug);
        }
        $this->deny(fn () => serialize($r));
        foreach (['../PL_010_V1.30', 'PL_999_V9'] as $schema) {
            $this->deny(fn () => new NFeCorrectionInterpreter($schema));
        }
    }

    public function test_offline_sign_restore_preserves_all_sequences_exact_unicode_xml_metacharacters_and_batch(): void
    {
        $m = $this->material();
        $environment = getenv();
        foreach ([1, 9, 10, 20] as $seq) {
            $r = F::request(reason: 'Corrige-se o local para <GALPAO> & Rua Árvore.', sequence: $seq);
            $p = $this->prepare($m, $r);
            self::assertStringContainsString('<nSeqEvento>'.$seq.'</nSeqEvento>', $p->signedXml());
            self::assertStringContainsString('&lt;GALPAO&gt; &amp; Rua Árvore.', $p->signedXml());
            self::assertStringNotContainsString('<nProt>', $p->signedXml());
            self::assertStringContainsString(NFePreparedCorrection::USAGE_CONDITIONS, $p->signedXml());
            self::assertSame(hash('sha256', $p->signedXml()), $p->xmlHash);
            self::assertSame(hash('sha256', $p->requestXml()), $p->requestHash);
            $restored = NFePreparedCorrection::restore(E::configuration(), $p->signedXml(), $r);
            self::assertSame($p->requestXml(), $restored->requestXml());
            self::assertSame($p->signerFingerprint, $restored->signerFingerprint);
            $this->deny(fn () => serialize($p));
        }
        self::assertSame($environment, getenv());
    }

    public function test_thousand_characters_are_not_truncated_and_unsupported_schema_text_fails_without_normalization(): void
    {
        $m = $this->material();
        $r = F::request(reason: str_repeat('á', 1000));
        $p = $this->prepare($m, $r);
        self::assertStringContainsString($r->correction, $p->signedXml());
        self::assertSame(2000, strlen($r->correction));
        $this->deny(fn () => $this->prepare($m, F::request(reason: str_repeat('漢', 15))));
    }

    public function test_restore_rejects_changed_text_sequence_signature_conditions_wrapping_and_cancellation_event(): void
    {
        $m = $this->material();
        $r = F::request();
        $p = $this->prepare($m, $r);
        foreach ([str_replace('110110', '110111', $p->signedXml()), str_replace('<nSeqEvento>1</nSeqEvento>', '<nSeqEvento>2</nSeqEvento>', $p->signedXml()),
            str_replace($r->correction, 'Correcao alterada depois de assinar.', $p->signedXml()),
            str_replace('A Carta de Correcao e disciplinada', 'Condicao arbitraria', $p->signedXml()),
            '<wrapper>'.$p->signedXml().'</wrapper>', '<!DOCTYPE evento [<!ENTITY ext SYSTEM "file:///etc/passwd">]>'.$p->signedXml(),
            str_replace('http://www.w3.org/2000/09/xmldsig#rsa-sha1', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256', $p->signedXml())] as $bad) {
            $this->deny(fn () => NFePreparedCorrection::restore(E::configuration(), $bad, $r));
        }
        $other = new NFeCorrectionRequest($r->accessKey, 2, 1, $r->batchId, $r->occurredAt, 'Correcao alterada depois de assinar.');
        $bad = str_replace($r->correction, $other->correction, $p->signedXml());
        $this->deny(fn () => NFePreparedCorrection::restore(E::configuration(), $bad, $other));
        $cancel = (new NFeCancellationPreparer)->prepare(E::configuration(), $m, new DateTimeImmutable, C::request());
        $this->deny(fn () => NFePreparedCorrection::restore(E::configuration(), $cancel->signedXml(), $r));
    }

    public function test_interpreter_requires_135_exact_event_sequence_and_protocol_and_does_not_accept_cancellation_late_status(): void
    {
        $r = F::request(sequence: 20);
        $i = new NFeCorrectionInterpreter('PL_010_V1.30');
        $o = $i->interpret(F::response($r), $r);
        self::assertSame(NFeCorrectionState::Registered, $o->state);
        self::assertSame('135260000000002', $o->protocol);
        self::assertFalse($o->requiresReconciliation());
        foreach (['136', '155', '573'] as $status) {
            self::assertSame(NFeCorrectionState::Unknown, $i->interpret(F::response($r, $status), $r)->state);
        }
        foreach (['580', '594', '784', '203', '240'] as $status) {
            $result = $i->interpret(F::response($r, $status), $r);
            self::assertSame(NFeCorrectionState::Rejected, $result->state);
            self::assertTrue($result->requiresReconciliation());
        }
        foreach ([str_replace('<nSeqEvento>20</nSeqEvento>', '<nSeqEvento>1</nSeqEvento>', F::response($r)),
            str_replace('110110', '110111', F::response($r)), str_replace('<tpAmb>2</tpAmb>', '<tpAmb>1</tpAmb>', F::response($r)),
            str_replace('135260000000002', '000000000000000', F::response($r)), str_replace('<dhRegEvento>', '<dhRegEvento>invalid', F::response($r)),
            F::response($r, '135', '128').str_repeat(' ', 1048576), '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]>'.F::response($r),
            F::response($r, '135', '500')] as $bad) {
            self::assertSame(NFeCorrectionState::Unknown, $i->interpret($bad, $r)->state);
        }
    }

    public function test_real_client_sends_exact_signed_request_after_guard_once_and_preserves_raw_soap(): void
    {
        $m = $this->material();
        $r = F::request(sequence: 2);
        $p = $this->prepare($m, $r);
        $events = [];
        $xml = F::soap(F::response($r));
        $factory = new CorrectionTestTransportFactory(function () use (&$events, $p, $xml): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $params) use (&$events, $p, $xml): string {
                self::assertSame(['guard'], $events);
                $events[] = 'soap';
                self::assertSame($p->requestXml(), $params['nfeDadosMsg']);
                self::assertSame('nfeRecepcaoEvento', $method);

                return $xml;
            });

            return $soap;
        });
        $o = (new NFeCorrectionClient(new NFeRuntime($factory)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p, function ($hash) use (&$events, $p): void {
            self::assertSame($p->requestHash, $hash);
            $events[] = 'guard';
        });
        self::assertSame(['guard', 'soap'], $events);
        self::assertSame(NFeCorrectionState::Registered, $o->result->state);
        self::assertSame($xml, $o->responseXml());
        self::assertSame(hash('sha256', $xml), $o->responseHash);
        foreach ([json_encode($o), print_r($o, true)] as $d) {
            self::assertStringNotContainsString($r->accessKey, $d);
        }
        $this->deny(fn () => serialize($o));
        self::assertDirectoryDoesNotExist($factory->directories[0]);
    }

    public function test_guard_veto_propagates_without_transport_and_timeout_does_not_retry(): void
    {
        $m = $this->material();
        $r = F::request();
        $p = $this->prepare($m, $r);
        $factory = new CorrectionTestTransportFactory(function (): SoapInterface {
            $s = $this->createMock(SoapInterface::class);
            $s->expects(self::never())->method('send');

            return $s;
        });
        $veto = new \LogicException('Current authority refused');
        try {
            (new NFeCorrectionClient(new NFeRuntime($factory)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p, static fn () => throw $veto);
            self::fail('Guard veto swallowed');
        } catch (\LogicException $e) {
            self::assertSame($veto, $e);
        }
        self::assertDirectoryDoesNotExist($factory->directories[0]);
        $timeout = new CorrectionTestTransportFactory(function (): SoapInterface {
            $s = $this->createMock(SoapInterface::class);
            $s->expects(self::once())->method('send')->willThrowException(new \RuntimeException('Synthetic timeout'));

            return $s;
        });
        $o = (new NFeCorrectionClient(new NFeRuntime($timeout)))->transmit(E::configuration(), $m, new DateTimeImmutable, $p, static fn () => null);
        self::assertSame(NFeCorrectionState::Unknown, $o->result->state);
        self::assertNull($o->responseXml());
        self::assertDirectoryDoesNotExist($timeout->directories[0]);
    }

    public function test_one_tools_operation_cannot_send_second_event_or_switch_from_correction_to_cancellation(): void
    {
        $m = $this->material();
        $r = F::request();
        $p = $this->prepare($m, $r);
        $cancel = (new NFeCancellationPreparer)->prepare(E::configuration(), $m, new DateTimeImmutable, C::request());
        $factory = new CorrectionTestTransportFactory(function () use ($r): SoapInterface {
            $s = $this->createMock(SoapInterface::class);
            $s->expects(self::once())->method('send')->willReturn(F::response($r));

            return $s;
        });
        (new NFeRuntime($factory))->execute(E::configuration(), $m, new DateTimeImmutable, function (OperationTools $t) use ($p, $cancel): void {
            $t->correctPrepared($p, static fn () => null);
            $this->deny(fn () => $t->correctPrepared($p, static fn () => null));
            $this->deny(fn () => $t->cancelPrepared($cancel, static fn () => null));
        });
    }

    public function test_configuration_or_signer_mismatch_fails_before_guard_or_transport_creation(): void
    {
        $m = $this->material();
        $r = F::request();
        $p = $this->prepare($m, $r);
        $factory = new CorrectionTestTransportFactory(static fn () => throw new \LogicException('Factory must not be called'));
        $client = new NFeCorrectionClient(new NFeRuntime($factory));
        $guard = static fn () => throw new \LogicException('Guard must not be called');
        $this->deny(fn () => $client->transmit(E::configuration('19131243000197'), $m, new DateTimeImmutable, $p, $guard));
        $this->deny(fn () => $client->transmit(E::configuration(environment: 1), $m, new DateTimeImmutable, $p, $guard));
        $this->deny(fn () => $client->transmit(E::configuration(), $this->material(), new DateTimeImmutable, $p, $guard));
        self::assertSame([], $factory->directories);
    }

    public function test_persistent_client_isolates_certificates_context_and_exact_requests_a_b_a(): void
    {
        $a = $this->material();
        $b = $this->material('19131243000197');
        $current = null;
        $seen = [];
        $factory = new CorrectionTestTransportFactory(function (Certificate $cert) use (&$current, &$seen): SoapInterface {
            self::assertSame($current['p']->signerFingerprint, openssl_x509_fingerprint((string) $cert->publicKey, 'sha256'));
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturnCallback(function ($url, $method, $action, $version, $params) use (&$current, &$seen): string {
                self::assertSame($current['p']->requestXml(), $params['nfeDadosMsg']);
                $seen[] = $current['r']->accessKey;

                return F::response($current['r']);
            });

            return $soap;
        });
        $client = new NFeCorrectionClient(new NFeRuntime($factory));
        foreach ([['11222333000181', 2, $a, 1], ['19131243000197', 1, $b, 20], ['11222333000181', 2, $a, 2]] as [$issuer,$env,$m,$seq]) {
            $r = F::request($issuer, $env, sequence: $seq);
            $p = $this->prepare($m, $r, $issuer);
            $current = ['r' => $r, 'p' => $p];
            $o = $client->transmit(E::configuration($issuer, $env), $m, new DateTimeImmutable, $p, fn ($hash) => self::assertSame($p->requestHash, $hash));
            self::assertSame(NFeCorrectionState::Registered, $o->result->state);
        }
        self::assertSame([E::key(), E::key('19131243000197'), E::key()], $seen);
        self::assertCount(3, array_unique($factory->directories));
        foreach ($factory->directories as $dir) {
            self::assertDirectoryDoesNotExist($dir);
        }
    }

    public function test_soap_versions_ambiguous_events_and_foreign_service_do_not_hide_identity_mismatch(): void
    {
        $r = F::request();
        $i = new NFeCorrectionInterpreter('PL_010_V1.30');
        $raw = F::response($r);
        foreach (['http://www.w3.org/2003/05/soap-envelope', 'http://schemas.xmlsoap.org/soap/envelope/'] as $ns) {
            self::assertSame(NFeCorrectionState::Registered, $i->interpret(F::soap($raw, $ns), $r)->state);
        }
        $d = new \DOMDocument;
        $d->loadXML($raw);
        $event = $d->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'retEvento')->item(0)->C14N(false, false);
        $without = clone $d;
        $without->documentElement->removeChild($without->getElementsByTagNameNS('http://www.portalfiscal.inf.br/nfe', 'retEvento')->item(0));
        foreach ([str_replace('</retEnvEvento>', $event.'</retEnvEvento>', $raw), $without->saveXML($without->documentElement),
            str_replace('NFeRecepcaoEvento4', 'NFeConsultaProtocolo4', F::soap($raw)),
            str_replace('</retEnvEvento>', '<foreign xmlns="urn:foreign"/></retEnvEvento>', $raw)] as $bad) {
            self::assertSame(NFeCorrectionState::Unknown, $i->interpret($bad, $r)->state);
        }
    }

    public function test_oversized_observation_retains_only_hash_and_length_and_not_raw_xml_in_debug(): void
    {
        $r = F::request();
        $raw = F::response($r).str_repeat(' ', NFeCorrectionInterpreter::MAX_BYTES);
        $i = new NFeCorrectionInterpreter('PL_010_V1.30');
        $o = new NFeCorrectionObservation($i->interpret($raw, $r), $raw);
        self::assertSame(NFeCorrectionState::Unknown, $o->result->state);
        self::assertNull($o->responseXml());
        self::assertSame(strlen($raw), $o->responseBytes);
        self::assertSame(hash('sha256', $raw), $o->responseHash);
        self::assertStringNotContainsString($r->accessKey, json_encode($o));
        self::assertStringNotContainsString('<retEnvEvento', print_r($o, true));
    }

    public function test_schema_wrappers_and_typed_restore_cannot_promote_another_event_kind(): void
    {
        $this->deny(fn () => NFeCancellationXml::schemaPath('PL_010_V1.30', 'CCe'));
        $this->deny(fn () => NFeCorrectionXml::schemaPath('PL_010_V1.30', 'eventoCancNFe'));
        $m = $this->material();
        $r = F::request();
        $p = $this->prepare($m, $r);
        $this->deny(fn () => NFePreparedCancellation::restore(E::configuration(), $p->signedXml(), C::request()));
        $cancel = (new NFeCancellationPreparer)->prepare(E::configuration(), $m, new DateTimeImmutable, C::request());
        $factory = new CorrectionTestTransportFactory(function (): SoapInterface {
            $soap = $this->createMock(SoapInterface::class);
            $soap->expects(self::once())->method('send')->willReturn(C::response(C::request()));

            return $soap;
        });
        (new NFeRuntime($factory))->execute(E::configuration(), $m, new DateTimeImmutable, function (OperationTools $t) use ($p, $cancel): void {
            $t->cancelPrepared($cancel, static fn () => null);
            $this->deny(fn () => $t->correctPrepared($p, static fn () => null));
        });
    }

    public function test_alphanumeric_request_is_preserved_but_installed_event_id_schema_is_not_bypassed(): void
    {
        $issuer = 'AB12CD34000199';
        $r = F::request($issuer);
        self::assertStringContainsString($issuer, $r->accessKey);
        self::assertStringContainsString($issuer, $r->eventId());
        $this->deny(fn () => $this->prepare($this->material(), $r, $issuer));
    }
}

final class CorrectionTestTransportFactory implements SoapTransportFactory
{
    public array $directories = [];

    public function __construct(private \Closure $callback) {}

    public function create(Certificate $c, string $dir): SoapInterface
    {
        $this->directories[] = $dir;

        return ($this->callback)($c);
    }
}
