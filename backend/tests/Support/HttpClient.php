<?php

declare(strict_types=1);

namespace Stolpersteine\Tests\Support;

/**
 * Kleiner HTTP-Client für API- und Website-Tests mit eigenem Cookie-Speicher (Session).
 */
final class HttpClient
{
    private string $cookieDatei;

    public function __construct(private string $basis)
    {
        $this->cookieDatei = tempnam(sys_get_temp_dir(), 'stst-cookie');
    }

    public function __destruct()
    {
        @unlink($this->cookieDatei);
    }

    /**
     * @param array|string|null $body Array → JSON, String → roh
     * @param array<string, mixed>|null $multipart Formularfelder; CURLFile für Dateien
     * @return array{status: int, body: string, json: mixed, header: array<string, string>}
     */
    public function anfrage(string $methode, string $pfad, array|string|null $body = null, ?array $multipart = null, array $header = []): array
    {
        $ch = curl_init($this->basis . $pfad);
        $kopf = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $methode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR      => $this->cookieDatei,
            CURLOPT_COOKIEFILE     => $this->cookieDatei,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HEADERFUNCTION => function ($ch, string $zeile) use (&$kopf): int {
                if (str_contains($zeile, ':')) {
                    [$k, $v] = explode(':', $zeile, 2);
                    $kopf[strtolower(trim($k))] = trim($v);
                }
                return strlen($zeile);
            },
        ]);
        if ($multipart !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
        } elseif (is_array($body)) {
            $header[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        } elseif (is_string($body)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($header !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        }
        $antwort = curl_exec($ch);
        if ($antwort === false) {
            throw new \RuntimeException('HTTP-Fehler: ' . curl_error($ch));
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return [
            'status' => $status,
            'body'   => (string) $antwort,
            'json'   => json_decode((string) $antwort, true),
            'header' => $kopf,
        ];
    }

    public function get(string $pfad): array
    {
        return $this->anfrage('GET', $pfad);
    }

    public function post(string $pfad, array|string|null $body = null): array
    {
        return $this->anfrage('POST', $pfad, $body);
    }

    public function put(string $pfad, array $body): array
    {
        return $this->anfrage('PUT', $pfad, $body);
    }

    public function delete(string $pfad): array
    {
        return $this->anfrage('DELETE', $pfad);
    }
}
