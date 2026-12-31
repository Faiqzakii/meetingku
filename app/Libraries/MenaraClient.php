<?php

namespace App\Libraries;

use InvalidArgumentException;
use RuntimeException;

final class MenaraClient
{
    private \Closure $send;

    public function __construct(
        private string $url,
        #[\SensitiveParameter] private string $key,
        ?\Closure $send = null,
    ) {
        $this->send = $send ?? self::request(...);
        $this->url = rtrim($url, '/');
        if (!filter_var($this->url, FILTER_VALIDATE_URL)
            || !preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]+)?\z~i', $this->url)
            || !preg_match('/\A[\x21-\x7e]+\z/', $key)) {
            throw new InvalidArgumentException('Periksa MENARA_URL dan MENARA_API_KEY.');
        }
    }

    public static function configured(): self
    {
        return new self((string) env('MENARA_URL', 'https://menara.kaltarastats.id'), (string) env('MENARA_API_KEY', ''));
    }

    public function __invoke(string $endpoint, array $query): array
    {
        if (!in_array($endpoint, ['snapshot', 'changes'], true)) {
            throw new InvalidArgumentException('Endpoint Menara tidak valid.');
        }
        $url = $this->url . '/api/sync/v1/pegawai/' . $endpoint . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $body = '';
        $status = ($this->send)($url, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $this->key],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 8 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($status !== 200) {
            throw new RuntimeException('Permintaan Menara gagal.');
        }
        $response = json_decode($body, true, 32);
        if (!is_array($response) || array_is_list($response)) {
            throw new RuntimeException('Respons Menara tidak valid.');
        }
        return $response;
    }

    private static function request(string $url, #[\SensitiveParameter] array $options): int
    {
        $handle = curl_init($url);
        if (!$handle || !curl_setopt_array($handle, $options) || !curl_exec($handle)) {
            return 0;
        }
        return curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    }
}
