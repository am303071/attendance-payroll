<?php

declare(strict_types=1);

final class GoogleSheets
{
    private array $credentials;
    private string $spreadsheetId;
    private ?string $accessToken = null;
    private int $tokenExpiresAt = 0;

    public function __construct(
        string $credentialsPath,
        string $spreadsheetId
    ) {
        if (!is_file($credentialsPath) || !is_readable($credentialsPath)) {
            throw new RuntimeException('Google credentials file is unavailable.');
        }

        $credentials = json_decode(
            file_get_contents($credentialsPath),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        foreach (['client_email', 'private_key', 'token_uri'] as $field) {
            if (empty($credentials[$field]) || !is_string($credentials[$field])) {
                throw new RuntimeException('Required Google credential is missing.');
            }
        }

        if (($credentials['type'] ?? '') !== 'service_account') {
            throw new RuntimeException('Invalid Google credential type.');
        }

        if (trim($spreadsheetId) === '') {
            throw new InvalidArgumentException('Spreadsheet ID is required.');
        }

        $this->credentials = $credentials;
        $this->spreadsheetId = $spreadsheetId;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function request(
        string $url,
        array $headers = [],
        ?array $postFields = null
    ): array {
        $handle = curl_init($url);

        if ($handle === false) {
            throw new RuntimeException('Could not initialize HTTP request.');
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($postFields !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = http_build_query($postFields);
        }

        if (!curl_setopt_array($handle, $options)) {
            throw new RuntimeException('Could not configure HTTP request.');
        }

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);

        // curl_close() is unnecessary in PHP 8+.
        unset($handle);

        if ($body === false) {
            throw new RuntimeException('HTTP request failed: ' . $error);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new RuntimeException('Google returned an invalid response.');
        }

        if ($status < 200 || $status >= 300) {
            $message = $data['error']['message']
                ?? $data['error_description']
                ?? 'Unknown Google API error';

            throw new RuntimeException(
                'Google API HTTP ' . $status . ': ' . $message
            );
        }

        return $data;
    }

    private function getAccessToken(): string
    {
        if (
            $this->accessToken !== null
            && time() < $this->tokenExpiresAt - 60
        ) {
            return $this->accessToken;
        }

        $now = time();

        $header = self::base64UrlEncode(json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ], JSON_THROW_ON_ERROR));

        $claims = self::base64UrlEncode(json_encode([
            'iss' => $this->credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/spreadsheets',
            'aud' => $this->credentials['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_THROW_ON_ERROR));

        $unsigned = $header . '.' . $claims;
        $key = openssl_pkey_get_private(
            $this->credentials['private_key']
        );

        if ($key === false) {
            throw new RuntimeException('Google private key could not be loaded.');
        }

        if (!openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign Google authentication request.');
        }

        $jwt = $unsigned . '.' . self::base64UrlEncode($signature);

        $response = $this->request(
            $this->credentials['token_uri'],
            ['Content-Type: application/x-www-form-urlencoded'],
            [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]
        );

        if (empty($response['access_token'])) {
            throw new RuntimeException('Google access token was not returned.');
        }

        $this->accessToken = $response['access_token'];
        $this->tokenExpiresAt = $now
            + (int) ($response['expires_in'] ?? 3600);

        return $this->accessToken;
    }

    public function batchUpdate(array $requests): array
    {
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
            . rawurlencode($this->spreadsheetId) . ':batchUpdate';
        $payload = json_encode(['requests' => $requests], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->getAccessToken(),
                'Content-Type: application/json',
            ],
        ]);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        unset($handle);
        if ($body === false) {
            throw new RuntimeException('Google Sheets request failed: ' . $error);
        }
        $data = json_decode($body, true);
        if (!is_array($data) || $status < 200 || $status >= 300) {
            throw new RuntimeException('Google Sheets HTTP ' . $status . ': ' . ($data['error']['message'] ?? 'Invalid response'));
        }
        return $data;
    }

    public function getSpreadsheetMetadata(): array
    {
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
            . rawurlencode($this->spreadsheetId)
            . '?fields='
            . rawurlencode(
                'spreadsheetId,properties(title),sheets(properties(sheetId,title,index))'
            );

        return $this->request(
            $url,
            ['Authorization: Bearer ' . $this->getAccessToken()]
        );
    }

    public function getValues(string $range): array
    {
        if (trim($range) === '') {
            throw new InvalidArgumentException('Sheet range is required.');
        }

        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
            . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range);

        return $this->request(
            $url,
            ['Authorization: Bearer ' . $this->getAccessToken()]
        );
    }

    public function updateValues(string $range, array $rows): array
    {
        if (trim($range) === '') {
            throw new InvalidArgumentException('Sheet range is required.');
        }

        if ($rows === []) {
            throw new InvalidArgumentException('At least one row is required.');
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each row must be an array.');
            }
        }

        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
            . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range)
            . '?valueInputOption=RAW';

        $payload = json_encode([
            'majorDimension' => 'ROWS',
            'values' => array_values($rows),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $handle = curl_init($url);

        if ($handle === false) {
            throw new RuntimeException('Could not initialize HTTP request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->getAccessToken(),
                'Content-Type: application/json',
            ],
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        unset($handle);

        if ($body === false) {
            throw new RuntimeException('Google Sheets request failed: ' . $error);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new RuntimeException('Google returned an invalid response.');
        }

        if ($status < 200 || $status >= 300) {
            $message = $data['error']['message'] ?? 'Unknown Google API error';
            throw new RuntimeException(
                'Google Sheets HTTP ' . $status . ': ' . $message
            );
        }

        return $data;
    }

    public function appendValues(string $range, array $rows): array
    {
        if (trim($range) === '') {
            throw new InvalidArgumentException('Sheet range is required.');
        }

        if ($rows === []) {
            throw new InvalidArgumentException('At least one row is required.');
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each row must be an array.');
            }
        }

        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
            . rawurlencode($this->spreadsheetId)
            . '/values/' . rawurlencode($range)
            . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';

        $payload = json_encode([
            'majorDimension' => 'ROWS',
            'values' => array_values($rows),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        $handle = curl_init($url);

        if ($handle === false) {
            throw new RuntimeException('Could not initialize HTTP request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->getAccessToken(),
                'Content-Type: application/json',
            ],
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        $error = curl_error($handle);
        unset($handle);

        if ($body === false) {
            throw new RuntimeException('Google Sheets request failed: ' . $error);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new RuntimeException('Google returned an invalid response.');
        }

        if ($status < 200 || $status >= 300) {
            $message = $data['error']['message'] ?? 'Unknown Google API error';
            throw new RuntimeException(
                'Google Sheets HTTP ' . $status . ': ' . $message
            );
        }

        return $data;
    }

}
