<?php

declare(strict_types=1);

interface FreshRSS_MathRender_RendererClientInterface
{
    /**
     * @param list<array{tex:string,display:bool}> $expressions
     * @return list<array{ok:bool,mathml?:string,error?:string}>
     */
    public function render(array $expressions): array;
}

final class FreshRSS_MathRender_RendererException extends RuntimeException
{
    public function __construct(public readonly string $category)
    {
        parent::__construct($category);
    }
}

final class FreshRSS_MathRender_HttpRendererClient implements FreshRSS_MathRender_RendererClientInterface
{
    private const MAX_REQUEST_BYTES = 262144;

    private string $endpoint;

    public function __construct(string $baseUrl, private readonly int $timeoutMilliseconds = 2000)
    {
        $this->endpoint = rtrim($baseUrl, '/') . '/v1/render';
    }

    public function render(array $expressions): array
    {
        if (!function_exists('curl_init')) {
            throw new FreshRSS_MathRender_RendererException('curl_unavailable');
        }

        try {
            $body = json_encode(['expressions' => $expressions], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new FreshRSS_MathRender_RendererException('request_encoding');
        }

        if (strlen($body) > self::MAX_REQUEST_BYTES) {
            throw new FreshRSS_MathRender_RendererException('request_too_large');
        }

        $curl = curl_init($this->endpoint);
        if ($curl === false) {
            throw new FreshRSS_MathRender_RendererException('renderer_unavailable');
        }

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min(500, $this->timeoutMilliseconds),
            CURLOPT_TIMEOUT_MS => $this->timeoutMilliseconds,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        $responseBody = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_errno($curl);
        curl_close($curl);

        if (!is_string($responseBody) || $curlError !== 0 || $status !== 200) {
            throw new FreshRSS_MathRender_RendererException('renderer_unavailable');
        }

        try {
            $decoded = json_decode($responseBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new FreshRSS_MathRender_RendererException('invalid_response');
        }

        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            throw new FreshRSS_MathRender_RendererException('invalid_response');
        }

        $results = array_values($decoded['results']);
        if (count($results) !== count($expressions)) {
            throw new FreshRSS_MathRender_RendererException('invalid_response');
        }

        foreach ($results as $result) {
            if (!is_array($result) || !isset($result['ok']) || !is_bool($result['ok'])) {
                throw new FreshRSS_MathRender_RendererException('invalid_response');
            }
            if ($result['ok'] === true && (!isset($result['mathml']) || !is_string($result['mathml']))) {
                throw new FreshRSS_MathRender_RendererException('invalid_response');
            }
            if ($result['ok'] === false && (!isset($result['error']) || !is_string($result['error']))) {
                throw new FreshRSS_MathRender_RendererException('invalid_response');
            }
        }

        /** @var list<array{ok:bool,mathml?:string,error?:string}> $results */
        return $results;
    }
}

