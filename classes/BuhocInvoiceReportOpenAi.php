<?php
/**
 * Buhoc Invoice Report for Accountants · call to ChatGPT (OpenAI Responses API), the second
 * option after Claude.
 *
 * Plain cURL, so it works on every PHP version of the module (7.2 or later) and needs no SDK.
 * Asks for a JSON answer that follows the same schema as Claude (structured outputs, strict) and
 * OpenAI does not store the request (store: false). Returns the same array as Claude::json():
 * errors before the answer are thrown as RuntimeException with a short code (auth, credit, busy,
 * connection); errors of an answer that was billed come back in 'error' with the usage.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class BuhocInvoiceReportOpenAi
{
    public const ENDPOINT = 'https://api.openai.com/v1/responses';

    /** For the tests: replaces the HTTP call with a function (body) => [status, decoded answer]. */
    public static $transport = null;

    /**
     * @return array data, error, model, usage [input, output, cache_read, cache_write]
     */
    public static function json($key, $model, $system, $text, array $schema)
    {
        $response = self::request($key, [
            'model' => $model,
            'input' => [
                ['role' => 'developer', 'content' => $system],
                ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => $text]]],
            ],
            'text' => ['format' => ['type' => 'json_schema', 'name' => 'invoice_report', 'schema' => $schema, 'strict' => true]],
            'max_output_tokens' => 16000,
            'reasoning' => ['effort' => 'medium'],
            'store' => false,
        ]);

        return self::parse($response, $model);
    }

    /** Turns an answer of the Responses API into the array of Claude::json(). Public for the tests. */
    public static function parse(array $response, $model)
    {
        $texts = [];
        $refused = false;
        foreach ((array) (isset($response['output']) ? $response['output'] : []) as $item) {
            if (!is_array($item) || (isset($item['type']) ? $item['type'] : '') !== 'message') {
                continue;
            }
            foreach ((array) (isset($item['content']) ? $item['content'] : []) as $part) {
                $type = is_array($part) && isset($part['type']) ? $part['type'] : '';
                if ($type === 'output_text') {
                    $texts[] = (string) (isset($part['text']) ? $part['text'] : '');
                } elseif ($type === 'refusal') {
                    $refused = true;
                }
            }
        }
        $incomplete = (isset($response['status']) ? $response['status'] : '') === 'incomplete'
            ? (string) (isset($response['incomplete_details']['reason']) ? $response['incomplete_details']['reason'] : '') : '';
        $error = '';
        $data = null;
        if (($refused && !$texts) || $incomplete === 'content_filter') {
            $error = 'refusal';
        } elseif ($incomplete !== '') {
            $error = 'truncated';
        } else {
            $data = json_decode(implode('', $texts), true);
            if (!is_array($data)) {
                $data = null;
                $error = 'unreadable';
            }
        }
        $usage = isset($response['usage']) && is_array($response['usage']) ? $response['usage'] : [];
        // OpenAI counts the cached tokens inside input_tokens.
        $cached = (int) (isset($usage['input_tokens_details']['cached_tokens']) ? $usage['input_tokens_details']['cached_tokens'] : 0);

        return [
            'data' => $data,
            'error' => $error,
            'model' => (string) (isset($response['model']) ? $response['model'] : $model),
            'usage' => [
                'input' => max(0, (int) (isset($usage['input_tokens']) ? $usage['input_tokens'] : 0) - $cached),
                'output' => (int) (isset($usage['output_tokens']) ? $usage['output_tokens'] : 0),
                'cache_read' => $cached,
                'cache_write' => 0,
            ],
        ];
    }

    /** POST with two retries for rate limits and server errors; billing and quota errors are not retried. */
    private static function request($key, array $body)
    {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        for ($attempt = 0; ; ++$attempt) {
            list($status, $data) = self::$transport ? call_user_func(self::$transport, $body) : self::post($key, $json);
            if ($status >= 200 && $status < 300 && is_array($data)) {
                return $data;
            }
            $code = (string) (isset($data['error']['code']) ? $data['error']['code'] : '');
            $billing = in_array($code, ['insufficient_quota', 'credit_balance_exhausted'], true);
            // Spending limits set by the customer: organization_, project_ or api_key_spend_limit_exceeded.
            $limit = substr($code, -21) === '_spend_limit_exceeded' || in_array($code, ['billing_hard_limit_reached', 'organization_usage_limit_exceeded'], true);
            if (in_array($status, [429, 500, 502, 503], true) && !$billing && !$limit && $attempt < 2) {
                if (!self::$transport) {
                    usleep(($attempt + 1) * 800000);
                }
                continue;
            }
            if ($status === 0) {
                throw new RuntimeException('connection');
            }
            if ($code === 'ip_not_authorized') {
                throw new RuntimeException('ip');
            }
            if ($limit) {
                throw new RuntimeException('limit');
            }
            if ($status === 401 || $status === 403) {
                throw new RuntimeException('auth');
            }
            if ($billing) {
                throw new RuntimeException('credit');
            }
            if (in_array($status, [429, 500, 502, 503], true)) {
                throw new RuntimeException('busy');
            }
            if (class_exists('PrestaShopLogger')) {
                $message = isset($data['error']['message']) ? (string) $data['error']['message'] : '';
                PrestaShopLogger::addLog('Buhoc Invoice Report AI: OpenAI HTTP ' . $status . ' ' . $code . ' ' . substr($message, 0, 300), 3, null, 'Buhocinvoicereport', 0, true);
            }

            throw new RuntimeException('HTTP ' . $status . ($code !== '' ? ' ' . $code : ''));
        }
    }

    /** @return array [status, decoded answer]; status 0 if the server cannot be reached. */
    private static function post($key, $json)
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('connection');
        }
        $curl = curl_init(self::ENDPOINT);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 180,
        ]);
        $answer = curl_exec($curl);
        $status = $answer === false ? 0 : (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($curl); // A no-op since PHP 8.0 and deprecated in 8.5.
        }

        return [$status, $answer === false ? null : json_decode((string) $answer, true)];
    }
}
