<?php

declare(strict_types=1);

namespace Tests\Runtime;

use NFePHP\Common\Keys;
use PHPUnit\Framework\TestCase;
use sabbajohn\FiscalCore\Runtime\NFeExpectedDocument;
use sabbajohn\FiscalCore\Runtime\NFeOperationState;
use sabbajohn\FiscalCore\Runtime\NFeRejectionCodes;
use sabbajohn\FiscalCore\Runtime\NFeResponseInterpreter;
use sabbajohn\FiscalCore\Runtime\RuntimeException;

final class NFeResponseInterpreterTest extends TestCase
{
    private const RECEIPT = '351000000000001';

    private function interpreter(): NFeResponseInterpreter
    {
        return new NFeResponseInterpreter('PL_010_V1.30');
    }

    private function expected(string $issuer = '11111111000111', int $model = 55, int $env = 2): NFeExpectedDocument
    {
        return new NFeExpectedDocument(Keys::build(35, 26, 11, $issuer, $model, 1, 1, 1, '87654321'), $env,
            base64_encode(sha1('synthetic-'.$issuer, true)));
    }

    private function protocol(NFeExpectedDocument $expected, string $status = '100', ?string $number = '135260000000001', bool $digest = true): string
    {
        return '<protNFe versao="4.00"><infProt><tpAmb>'.$expected->environment.'</tpAmb><verAplic>SP_TEST</verAplic>'
            .'<chNFe>'.$expected->accessKey.'</chNFe><dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'
            .($number === null ? '' : '<nProt>'.$number.'</nProt>')
            .($digest ? '<digVal>'.$expected->digestValue.'</digVal>' : '')
            .'<cStat>'.$status.'</cStat><xMotivo>Fixture sintetica</xMotivo></infProt></protNFe>';
    }

    private function response(string $status = '104', string $detail = '', bool $receipt = false, int $env = 2): string
    {
        $root = $receipt ? 'retConsReciNFe' : 'retEnviNFe';

        return '<'.$root.' xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><tpAmb>'.$env.'</tpAmb>'
            .'<verAplic>SP_TEST</verAplic>'.($receipt ? '<nRec>'.self::RECEIPT.'</nRec>' : '')
            .'<cStat>'.$status.'</cStat><xMotivo>Fixture sintetica</xMotivo><cUF>35</cUF>'
            .'<dhRecbto>2026-11-30T10:00:00-03:00</dhRecbto>'.$detail.'</'.$root.'>';
    }

    public function test_batch_acceptance_pending_and_authorization_are_distinct(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        $accepted = $reader->submission($this->response('103', '<infRec><nRec>'.self::RECEIPT.'</nRec><tMed>1</tMed></infRec>'), $expected);
        self::assertSame(NFeOperationState::Accepted, $accepted->state);
        self::assertSame(self::RECEIPT, $accepted->receipt);
        self::assertNull($accepted->protocol);
        self::assertTrue($accepted->requiresReconciliation());
        $pending = $reader->receipt($this->response('105', receipt: true), $expected, self::RECEIPT);
        self::assertSame(NFeOperationState::Pending, $pending->state);
        self::assertTrue($pending->requiresReconciliation());
        $processed = $reader->submission($this->response(), $expected);
        self::assertSame(NFeOperationState::Unknown, $processed->state);
        self::assertSame('document_protocol_missing_or_ambiguous', $processed->reason);
        foreach (['100', '150'] as $status) {
            foreach (['135260000000001', '13526000000000001'] as $number) {
                $authorized = $reader->submission($this->response(detail: $this->protocol($expected, $status, $number)), $expected);
                self::assertSame(NFeOperationState::Authorized, $authorized->state);
                self::assertSame('104', $authorized->batchStatus);
                self::assertSame($status, $authorized->documentStatus);
                self::assertSame($number, $authorized->protocol);
                self::assertSame('2026-11-30T10:00:00-03:00', $authorized->receivedAt);
                self::assertFalse($authorized->requiresReconciliation());
            }
        }
    }

    public function test_receipt_result_selects_only_the_expected_protocol_from_a_batch(): void
    {
        $expected = $this->expected();
        $other = $this->expected('22222222000122');
        $xml = $this->response(detail: $this->protocol($other, '297', null, false).$this->protocol($expected), receipt: true);
        $r = $this->interpreter()->receipt($xml, $expected, self::RECEIPT);
        self::assertSame(NFeOperationState::Authorized, $r->state);
        self::assertSame(self::RECEIPT, $r->receipt);
        $duplicate = $this->response(detail: $this->protocol($expected).$this->protocol($expected), receipt: true);
        self::assertSame('document_protocol_missing_or_ambiguous', $this->interpreter()->receipt($duplicate, $expected, self::RECEIPT)->reason);
    }

    public function test_request_rejection_document_rejection_and_denial_have_different_meanings(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        foreach (['215', '225', '297', '298'] as $status) {
            $request = $reader->submission($this->response($status), $expected);
            self::assertSame(NFeOperationState::Rejected, $request->state);
            self::assertSame('request', $request->rejectionScope);
            self::assertNull($request->documentStatus);
            self::assertTrue($request->requiresReconciliation());
            $document = $reader->submission($this->response(detail: $this->protocol($expected, $status, null, false)), $expected);
            self::assertSame(NFeOperationState::Rejected, $document->state);
            self::assertSame('document', $document->rejectionScope);
            self::assertSame($status, $document->documentStatus);
            self::assertFalse($document->requiresReconciliation());
        }
        foreach (['110'] as $status) {
            $denied = $reader->submission($this->response(detail: $this->protocol($expected, $status)), $expected);
            self::assertSame(NFeOperationState::Denied, $denied->state);
            self::assertNotNull($denied->protocol);
        }
    }

    public function test_duplicate_unknown_and_non_emission_statuses_never_imply_authorization_or_retry(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        foreach (['101', '102', '106', '107', '108', '109', '128', '135', '136', '204', '205', '206', '218', '301', '539', '635', '999', '1234'] as $status) {
            foreach ([$this->response($status), $this->response(detail: $this->protocol($expected, $status))] as $xml) {
                $result = $reader->submission($xml, $expected);
                self::assertSame(NFeOperationState::Unknown, $result->state, $status);
                self::assertTrue($result->requiresReconciliation());
                self::assertNull($result->protocol);
            }
        }
        self::assertSame(NFeOperationState::Unknown, $reader->receipt($this->response('106', receipt: true), $expected, self::RECEIPT)->state);
        self::assertSame('transport_outcome_unknown', $reader->transportFailure()->reason);
    }

    public function test_official_rejection_table_is_explicit_and_reserved_uncertain_states_are_never_finalized(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        self::assertCount(694, NFeRejectionCodes::CODES);
        self::assertSame(NFeRejectionCodes::CODES, array_values(array_unique(NFeRejectionCodes::CODES)));
        // Real classifications across the captured table, including current302/303 (not historical denials).
        foreach (['203', '207', '302', '303', '489', '550', '694', '978'] as $status) {
            self::assertSame(NFeOperationState::Rejected, $reader->submission($this->response($status), $expected)->state, $status);
            self::assertSame(NFeOperationState::Rejected, $reader->submission($this->response(detail: $this->protocol($expected, $status, null, false)), $expected)->state, $status);
        }
    }

    public function test_expected_key_environment_receipt_digest_and_complete_protocol_are_required(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        $a = $this->response(detail: $this->protocol($expected));
        $cases = [
            [$a, $this->expected('22222222000122'), 'document_protocol_missing_or_ambiguous'],
            [$this->response(detail: $this->protocol($expected), env: 1), $expected, 'response_environment_mismatch'],
            [$this->response(detail: $this->protocol($this->expected(env: 1))), $expected, 'protocol_environment_mismatch'],
            [str_replace($expected->digestValue, base64_encode(sha1('other', true)), $a), $expected, 'protocol_digest_mismatch'],
            [$this->response(detail: $this->protocol($expected, number: null)), $expected, 'protocol_evidence_incomplete'],
            [$this->response(detail: $this->protocol($expected, digest: false)), $expected, 'protocol_evidence_incomplete'],
        ];
        foreach ($cases as [$xml, $identity, $reason]) {
            $result = $reader->submission($xml, $identity);
            self::assertSame(NFeOperationState::Unknown, $result->state);
            self::assertSame($reason, $result->reason);
        }
        $r = $reader->receipt($this->response('105', receipt: true), $expected, '351000000000002');
        self::assertSame('response_receipt_mismatch', $r->reason);
    }

    public function test_strict_root_namespace_structure_and_schema_reject_recursive_spoofing(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        $valid = $this->response(detail: $this->protocol($expected));
        $cases = [
            '', 'HTTP 200', '<html>authorized</html>', '<retEnviNFe>',
            str_replace('http://www.portalfiscal.inf.br/nfe', 'urn:spoof', $valid),
            str_replace('<cStat>104</cStat>', '<wrapper><cStat>104</cStat></wrapper>', $valid),
            str_replace('<cStat>104</cStat>', '<cStat>104</cStat><cStat>100</cStat>', $valid),
            str_replace('<infProt>', '<infProt><cStat>100</cStat>', $valid),
            str_replace('<protNFe ', '<protNFe xmlns="urn:spoof" ', $valid),
            str_replace('versao="4.00"', 'versao="3.10"', $valid),
            str_replace('<cStat>104</cStat>', '<cStat>103</cStat>', $valid),
            $this->response('103'),
            $this->response('103', '<infRec><nRec>123</nRec><tMed>1</tMed></infRec>'),
            $this->response(detail: $this->protocol($expected).$this->protocol($expected)),
            '<root>'.$valid.'</root>',
        ];
        foreach ($cases as $xml) {
            self::assertSame(NFeOperationState::Unknown, $reader->submission($xml, $expected)->state);
        }
    }

    public function test_bounded_xml_rejects_entities_doctype_depth_nodes_and_processing_instructions_without_external_io(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        $valid = $this->response(detail: $this->protocol($expected));
        $cases = [
            '<!DOCTYPE retEnviNFe SYSTEM "file:///this-file-must-not-be-read">'.$valid,
            '<!DOCTYPE retEnviNFe [<!ENTITY xxe SYSTEM "http://127.0.0.1:1/no-request">]>'.str_replace('Fixture sintetica', '&xxe;', $valid),
            '<?unsafe do-not-execute?>'.$valid,
            str_repeat(' ', NFeResponseInterpreter::MAX_BYTES + 1),
            str_repeat('<x>', 33).$valid.str_repeat('</x>', 33),
            str_replace('</retEnviNFe>', str_repeat('<!--node-->', 8200).'</retEnviNFe>', $valid),
        ];
        $before = libxml_use_internal_errors();
        foreach ($cases as $xml) {
            self::assertSame('response_invalid', $reader->submission($xml, $expected)->reason);
            self::assertSame($before, libxml_use_internal_errors());
        }
    }

    public function test_exact_soap_wrappers_are_supported_but_faults_headers_and_extra_payloads_cannot_authorize(): void
    {
        $reader = $this->interpreter();
        $expected = $this->expected();
        $payload = $this->response(detail: $this->protocol($expected));
        foreach (['http://www.w3.org/2003/05/soap-envelope', 'http://schemas.xmlsoap.org/soap/envelope/'] as $soap) {
            $prefix = '<s:Envelope xmlns:s="'.$soap.'"><s:Header/><s:Body>';
            $suffix = '</s:Body></s:Envelope>';
            $wrapped = '<nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeAutorizacao4">'.$payload.'</nfeResultMsg>';
            self::assertSame(NFeOperationState::Authorized, $reader->submission($prefix.$wrapped.$suffix, $expected)->state);
            self::assertSame(NFeOperationState::Unknown, $reader->submission(str_replace('<s:Header/>', '<s:Header/><s:Header/>', $prefix).$wrapped.$suffix, $expected)->state);
            foreach ([$payload, $wrapped.$wrapped, '<s:Fault>'.$wrapped.'</s:Fault>', str_replace('NFeAutorizacao4', 'NFeRetAutorizacao4', $wrapped)] as $bad) {
                self::assertSame(NFeOperationState::Unknown, $reader->submission($prefix.$bad.$suffix, $expected)->state);
            }
            $headerOnly = '<s:Envelope xmlns:s="'.$soap.'"><s:Header>'.$wrapped.'</s:Header><s:Body><s:Fault/></s:Body></s:Envelope>';
            self::assertSame(NFeOperationState::Unknown, $reader->submission($headerOnly, $expected)->state);
        }
        $receiptPayload = $this->response(detail: $this->protocol($expected), receipt: true);
        $receiptSoap = '<s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body>'
            .'<nfeResultMsg xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/NFeRetAutorizacao4">'.$receiptPayload.'</nfeResultMsg></s:Body></s:Envelope>';
        self::assertSame(NFeOperationState::Authorized, $reader->receipt($receiptSoap, $expected, self::RECEIPT)->state);
    }

    public function test_reused_interpreter_handles_a_b_a_without_retaining_xml_or_identity(): void
    {
        $reader = $this->interpreter();
        $a = $this->expected();
        $b = $this->expected('AB12CD34000199', 65, 1);
        foreach ([$a, $b, $a] as $expected) {
            $result = $reader->submission($this->response(detail: $this->protocol($expected), env: $expected->environment), $expected);
            self::assertSame(NFeOperationState::Authorized, $result->state);
            $wrong = $expected === $a ? $b : $a;
            self::assertSame(NFeOperationState::Unknown, $reader->submission($this->response(detail: $this->protocol($wrong)), $expected)->state);
            $serialized = json_encode($result, JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($expected->accessKey, $serialized);
            self::assertStringNotContainsString('Fixture sintetica', $serialized);
            self::assertStringNotContainsString('135260000000001', $serialized);
            self::assertStringNotContainsString($expected->digestValue, $serialized);
        }
    }

    public function test_invalid_identity_and_schema_fail_with_fixed_messages(): void
    {
        $expected = $this->expected();
        $badKey = substr($expected->accessKey, 0, 43).(($expected->accessKey[43] + 1) % 10);
        foreach ([[$badKey, 2, $expected->digestValue], [$expected->accessKey, 3, $expected->digestValue],
            [$expected->accessKey, 2, 'invalid'], [$expected->accessKey, 2, base64_encode('too-short')]] as $args) {
            try {
                new NFeExpectedDocument(...$args);
                self::fail('Invalid identity accepted');
            } catch (RuntimeException $e) {
                self::assertSame('Invalid expected NFe identity.', $e->getMessage());
            }
        }
        foreach (['../unsafe', 'PL_999_V999'] as $schema) {
            try {
                new NFeResponseInterpreter($schema);
                self::fail('Invalid schema accepted');
            } catch (RuntimeException $e) {
                self::assertStringNotContainsString($schema, $e->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        $this->interpreter()->receipt($this->response(), $expected, 'invalid');
    }
}
