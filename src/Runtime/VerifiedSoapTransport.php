<?php

declare(strict_types=1);

namespace sabbajohn\FiscalCore\Runtime;

use NFePHP\Common\Soap\SoapBase;

/** Operation-local HTTPS transport. Never delegates IO to the upstream SoapCurl. */
final class VerifiedSoapTransport extends SoapBase
{
    private const MAX_RESPONSE_BYTES = 1048576;

    // Cumulative across status lines, interim responses, headers and trailers.
    private const MAX_HEADER_BYTES = 65536;

    public function loadCA(string $capath)
    {
        if (! is_file($capath) || ! is_readable($capath)) {
            throw new RuntimeException('Invalid SOAP trust bundle.');
        }
        $this->casefaz = $capath;
    }

    public function disableSecurity($flag = false)
    {
        if ($flag !== false) {
            throw new RuntimeException('SOAP TLS verification is mandatory.');
        }

        return parent::disableSecurity(false);
    }

    public function setSecurityLevel(bool $param = false)
    {
        if ($param) {
            throw new RuntimeException('SOAP TLS security cannot be downgraded.');
        }

        return parent::setSecurityLevel(false);
    }

    public function setEncriptPrivateKey($encript = true)
    {
        if ($encript !== true) {
            throw new RuntimeException('SOAP private key encryption is mandatory.');
        }

        return parent::setEncriptPrivateKey(true);
    }

    public function send(
        $url,
        $operation = '',
        $action = '',
        $soapver = SOAP_1_2,
        $parameters = [],
        $namespaces = [],
        $request = '',
        $soapheader = null
    ) {
        // NFePHP supplies one quoted SOAPAction; accept that representation only.
        // Validate the inner value before constructing our own HTTP header.
        if (is_string($action) && strlen($action) >= 2 && $action[0] === '"' && str_ends_with($action, '"')) {
            $action = substr($action, 1, -1);
        }
        if (! in_array($soapver, [SOAP_1_1, SOAP_1_2], true)
            || ! is_string($action) || preg_match('/[\x00-\x20\x7f"\\\\]/', $action)) {
            throw new RuntimeException('Invalid SOAP request metadata.');
        }
        $this->requestBody = $this->makeEnvelopeSoap($request, $namespaces, $soapver, $soapheader);
        $headers = ['Content-Type' => $soapver === SOAP_1_2
            ? 'application/soap+xml; charset=utf-8'.($action === '' ? '' : '; action="'.$action.'"')
            : 'text/xml; charset=utf-8'];
        if ($soapver === SOAP_1_1 && $action !== '') {
            $headers['SOAPAction'] = '"'.$action.'"';
        }

        return $this->exchange($url, 'POST', $headers, $this->requestBody);
    }

    public function checkWsdlActive($url)
    {
        if (! is_string($url)) {
            throw new RuntimeException('Invalid SOAP endpoint.');
        }
        $raw = $this->exchange(str_ends_with(strtolower($url), '?wsdl') ? $url : $url.'?wsdl', 'GET', [], '');
        $dom = new \DOMDocument;
        if (! $dom->loadXML($raw, LIBXML_NONET) || $dom->getElementsByTagName('definitions')->length !== 1) {
            throw new RuntimeException('Invalid SOAP WSDL response.');
        }

        return true;
    }

    private function exchange(mixed $url, string $method, array $headers, string $body): string
    {
        $this->responseBody = '';
        $this->responseHead = '';
        $parts = is_string($url) ? parse_url($url) : false;
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('Invalid SOAP endpoint.');
        }
        // These checks also prevent inherited setters from weakening transport policy.
        if ($this->disablesec || $this->security_level || $this->debugmode || ! $this->encriptPrivateKey
            || $this->soaptimeout < 1 || $this->soaptimeout > 120
            || ! in_array($this->soapprotocol, [self::SSL_DEFAULT, self::SSL_TLSV1_2], true)) {
            throw new RuntimeException('Invalid SOAP transport security policy.');
        }
        $this->saveTemporarilyKeyFiles();
        $responseBody = '';
        $responseHead = '';
        try {
            $curl = curl_init();
            if ($curl === false) {
                throw new RuntimeException('SOAP HTTPS initialization failed.');
            }
            try {
                $options = [
                    CURLOPT_URL => $url,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_FRESH_CONNECT => true,
                    CURLOPT_FORBID_REUSE => true,
                    CURLOPT_SSLCERT => $this->tempdir.$this->certfile,
                    CURLOPT_SSLKEY => $this->tempdir.$this->prifile,
                    CURLOPT_KEYPASSWD => $this->temppass,
                    CURLOPT_CONNECTTIMEOUT => $this->soaptimeout,
                    CURLOPT_TIMEOUT => $this->soaptimeout,
                    CURLOPT_HTTP_VERSION => $this->httpver,
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_HEADER => false,
                    // Bound received bytes before appending, even without Content-Length.
                    CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody): int {
                        $bytes = strlen($chunk);
                        if ($bytes > self::MAX_RESPONSE_BYTES - strlen($responseBody)) {
                            return 0;
                        }
                        $responseBody .= $chunk;

                        return $bytes;
                    },
                    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHead): int {
                        $bytes = strlen($line);
                        if ($bytes > self::MAX_HEADER_BYTES - strlen($responseHead)) {
                            return 0;
                        }
                        $responseHead .= $line;

                        return $bytes;
                    },
                    // Do not inherit environment proxy credentials or negotiate replaying authentication.
                    CURLOPT_PROXY => empty($this->proxyIP) ? '' : $this->proxyIP.':'.$this->proxyPort,
                    CURLOPT_PROXYTYPE => CURLPROXY_HTTP,
                    CURLOPT_PROXYAUTH => CURLAUTH_BASIC,
                    CURLOPT_HTTPHEADER => ['Expect:'],
                ];
                if (! empty($this->casefaz)) {
                    $options[CURLOPT_CAINFO] = $this->casefaz;
                }
                if (! empty($this->proxyIP) && ! empty($this->proxyUser)) {
                    $options[CURLOPT_PROXYUSERPWD] = $this->proxyUser.':'.($this->proxyPass ?? '');
                }
                if ($method === 'POST') {
                    $options[CURLOPT_POST] = true;
                    $options[CURLOPT_POSTFIELDS] = $body;
                    foreach ($headers as $name => $value) {
                        $options[CURLOPT_HTTPHEADER][] = $name.': '.$value;
                    }
                }
                if (! curl_setopt_array($curl, $options)) {
                    throw new RuntimeException('SOAP HTTPS configuration failed.');
                }
                $completed = curl_exec($curl);
                $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
                if ($completed !== true || curl_errno($curl) !== 0) {
                    throw new RuntimeException('SOAP HTTPS exchange failed.');
                }
                $this->responseHead = $responseHead;
                $this->responseBody = $responseBody;
            } finally {
                curl_close($curl);
            }
            // A SOAP fault or redirect must never become a successful fiscal observation.
            if ($status !== 200 || trim($this->responseBody) === ''
                || stripos($this->responseBody, '<!DOCTYPE') !== false
                || stripos($this->responseBody, '<!ENTITY') !== false) {
                throw new RuntimeException('Invalid SOAP HTTP response.');
            }
            $previous = libxml_use_internal_errors(true);
            try {
                $valid = (new \DOMDocument)->loadXML($this->responseBody, LIBXML_NONET);
            } finally {
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
            }
            if (! $valid) {
                throw new RuntimeException('Invalid SOAP XML response.');
            }

            return $this->responseBody;
        } catch (\Throwable) {
            // Partial/invalid bytes are not a fiscal observation and must not escape.
            $this->responseBody = '';
            $this->responseHead = '';
            // Never expose payloads, temporary key paths or endpoint credentials through transport errors.
            throw new RuntimeException('SOAP HTTPS exchange failed.');
        }
    }
}
