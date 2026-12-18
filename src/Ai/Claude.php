<?php
/**
 * Buhoc Invoice Report for Accountants · call to Claude with the official Anthropic SDK.
 *
 * Loaded only on PHP 8.1 or later. Asks for a JSON answer that follows a schema (structured
 * output). Errors before the answer are thrown as RuntimeException with a short code that
 * BuhocInvoiceReportAi translates (auth, credit, busy, connection); errors of an answer that was
 * billed come back in 'error' (refusal, truncated, unreadable) with the usage.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */

namespace Buhoc\Module\InvoiceReport\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;

if (!defined('_PS_VERSION_')) {
    exit;
}

class Claude
{
    /**
     * @return array{data: ?array, error: string, model: string, usage: array{input: int, output: int, cache_read: int, cache_write: int}}
     */
    public static function json(string $key, string $model, string $system, string $text, array $schema): array
    {
        require_once _PS_MODULE_DIR_ . 'buhocinvoicereport/vendor/sdk/autoload.php';

        $options = ['maxRetries' => 2];
        if (class_exists(\Symfony\Component\HttpClient\Psr18Client::class)) {
            // PrestaShop 8 and 9 include Symfony HttpClient, which works as PSR-18 client. With a
            // client of its own, the timeout goes in the client and not in the SDK options.
            $options['transporter'] = new \Symfony\Component\HttpClient\Psr18Client(
                \Symfony\Component\HttpClient\HttpClient::create(['timeout' => 120, 'max_duration' => 180])
            );
        } else {
            $options['timeout'] = 120.0;
        }

        try {
            $client = new Client(apiKey: $key, requestOptions: $options);
            $response = $client->beta->messages->create(
                model: $model,
                maxTokens: 16000,
                system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                messages: [['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]]]],
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                // If a safety filter declines the request, another model answers it.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException|PermissionDeniedException $e) {
            throw new \RuntimeException('auth');
        } catch (PaymentRequiredException $e) {
            throw new \RuntimeException('credit');
        } catch (RateLimitException|OverloadedException $e) {
            throw new \RuntimeException('busy');
        } catch (APIConnectionException $e) {
            throw new \RuntimeException('connection');
        } catch (\Throwable $e) {
            \PrestaShopLogger::addLog('Buhoc Invoice Report AI: ' . get_class($e) . ': ' . substr($e->getMessage(), 0, 300), 3, null, 'Buhocinvoicereport', 0, true);
            throw new \RuntimeException((new \ReflectionClass($e))->getShortName());
        }

        $usage = $response->usage;
        $error = '';
        $data = null;
        if ((string) $response->stopReason === 'refusal') {
            $error = 'refusal';
        } elseif ((string) $response->stopReason === 'max_tokens') {
            $error = 'truncated';
        } else {
            $answer = '';
            foreach ($response->content as $block) {
                if ($block->type === 'text') {
                    $answer .= $block->text;
                }
            }
            $data = json_decode($answer, true);
            if (!is_array($data)) {
                $error = 'unreadable';
            }
        }

        return [
            'data' => $data,
            'error' => $error,
            'model' => (string) $response->model,
            'usage' => [
                'input' => (int) $usage->inputTokens,
                'output' => (int) $usage->outputTokens,
                'cache_read' => (int) ($usage->cacheReadInputTokens ?? 0),
                'cache_write' => (int) ($usage->cacheCreationInputTokens ?? 0),
            ],
        ];
    }
}
