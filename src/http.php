<?php

declare(strict_types=1);

/**
 * Minimaler HTTP-Client über PHP-Streams (kein cURL nötig).
 *
 * @param array<string, string> $headers
 * @return array{status: int, body: string}
 *
 * @SuppressWarnings("PHPMD.ErrorControlOperator") Fehler werden über Status und Rückgabewert ausgewertet.
 */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 10): array
{
    $headers += ['User-Agent' => 'Tankradar/1.0 (private portal)'];
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }

    $options = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ];
    if ($body !== null) {
        $options['http']['content'] = $body;
    }

    $response = @file_get_contents($url, false, stream_context_create($options));
    $status = 0;
    foreach (http_get_last_response_headers() ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
            $status = (int) $match[1];
        }
    }

    if ($response === false && $status === 0) {
        throw new RuntimeException('Keine Verbindung zu ' . parse_url($url, PHP_URL_HOST) . '.');
    }

    return ['status' => $status, 'body' => (string) $response];
}
