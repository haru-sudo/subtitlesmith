<?php

declare(strict_types=1);

namespace App\Translators;

use App\App;
use App\Clients\ClaudeClient;
use App\Models;
use App\Settings;

/**
 * Claude（Anthropic）翻訳プロバイダ。
 * プロンプトキャッシュとJSONスキーマ出力を活用する（最高精度）。
 */
final class ClaudeTranslator implements TranslatorInterface
{
    /** 思考トークンもmax_tokensに数えられるため、訳文の予算に上乗せする余裕 */
    private const THINKING_HEADROOM = 8000;

    private ClaudeClient $client;

    public function __construct()
    {
        $this->client = new ClaudeClient();
    }

    public function name(): string
    {
        return 'Claude';
    }

    public function isConfigured(): bool
    {
        return Settings::isConfigured('anthropic_api_key');
    }

    public function translateJson(string $systemText, string $userText, int $maxTokens, string $modelOverride = ''): array
    {
        // システムブロック（プロンプトキャッシュは設定で制御）
        $sysBlock = ['type' => 'text', 'text' => $systemText];
        if (Settings::getBool('prompt_cache', true)) {
            $sysBlock['cache_control'] = ['type' => 'ephemeral'];
        }

        $params = [
            'max_tokens' => $maxTokens + self::THINKING_HEADROOM,
            'system'     => [$sysBlock],
            'messages'   => [[
                'role'    => 'user',
                'content' => $userText,
            ]],
            'output_config' => [
                'format' => ['type' => 'json_schema', 'schema' => self::schema()],
            ],
        ];
        $model = $modelOverride !== '' ? $modelOverride : '';
        if ($model !== '' && Models::isValid($model)) {
            $params['model'] = $model;
        }

        $resp = $this->client->message($params);
        // end_turn 以外（schema_enforcement_failed / refusal / max_tokens 等）は出力が
        // スキーマどおりとは限らないので捨てる。未訳分は呼び出し側が分割して取り直す。
        $stop = (string) ($resp['stop_reason'] ?? '');
        if ($stop !== 'end_turn') {
            App::log("Claudeの翻訳応答を破棄: stop_reason={$stop}", 'translate');
            return [];
        }
        $text = ClaudeClient::textFrom($resp);
        $data = json_decode($text, true);
        return is_array($data) ? $data : [];
    }

    /** translations[].{id,ja} のJSONスキーマ */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'translations' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'properties' => [
                            'id' => ['type' => 'integer'],
                            'ja' => ['type' => 'string'],
                        ],
                        'required' => ['id', 'ja'],
                    ],
                ],
            ],
            'required' => ['translations'],
        ];
    }
}
