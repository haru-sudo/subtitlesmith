<?php

declare(strict_types=1);

namespace App;

/**
 * 動画編集ツール（OpenReel Video 日本語版など）への受け渡し。
 *
 * 「動画編集ツールで開く」を押すと、その動画と字幕だけを、決まった時間だけ読める受け渡し券を作り、
 * 編集ツールをその券の番地つきで開く。編集ツールはログインの Cookie を使わず、券だけで字幕と動画を取りに来る。
 *
 *  - 券は「動画のID・言語・期限」に署名したもの。別の動画や別の言語には使えず、期限が過ぎると読めない。
 *  - 署名の鍵は初めて使うときに自動で作り、app_settings に保存する（config.php の設定は不要）。
 *  - 別のサイトから読めるのは、設定した編集ツールのサイトだけ（CORS）。
 */
final class VideoEditorLink
{
    /** 券の有効時間（秒）。大きな動画のダウンロードが終わるまで持つ長さ */
    public const LIFETIME = 6 * 3600;

    private const KEY_NAME = 'video_editor_link_key';

    /** 編集ツールのアドレス。未設定や http(s) 以外なら ''（ボタンを出さない） */
    public static function editorUrl(): string
    {
        return self::normalizeUrl((string) Settings::get('video_editor_url', ''));
    }

    /** 使えるアドレスだけを返す。# 以降と ? 以降は使わない */
    public static function normalizeUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s"\'<>\\\\]/', $url)) {
            return '';
        }
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if (!is_array($p) || !in_array($scheme, ['https', 'http'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return '';
        }
        return $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '') . ($p['path'] ?? '/');
    }

    /** 編集ツールのサイト（スキーム + ホスト + ポート） */
    public static function editorOrigin(): string
    {
        $url = self::editorUrl();
        return $url === '' ? '' : (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $url);
    }

    public static function issue(int $videoId, string $lang, ?int $now = null): string
    {
        $body = self::b64((string) json_encode(['v' => $videoId, 'l' => $lang, 'e' => ($now ?? time()) + self::LIFETIME]));
        return $body . '.' . self::sign($body);
    }

    /** @return array{v:int,l:string,e:int}|null 券が正しく期限内なら中身 */
    public static function read(string $ticket, ?int $now = null): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || !is_int($data['v'] ?? null) || !is_string($data['l'] ?? null) || !is_int($data['e'] ?? null)) {
            return null;
        }
        return $data['e'] >= ($now ?? time()) ? $data : null;
    }

    /** 編集ツールを開く番地。券は # の後ろに入れる（どちらのサーバーの記録にも残らない） */
    public static function openUrl(string $handoverUrl): string
    {
        return self::editorUrl() . '#/import?from=' . rawurlencode($handoverUrl);
    }

    private static function sign(string $body): string
    {
        return self::b64(hash_hmac('sha256', $body, self::key(), true));
    }

    private static function key(): string
    {
        $key = (string) Settings::get(self::KEY_NAME, '');
        if (strlen($key) < 64) {
            $key = bin2hex(random_bytes(32));
            Settings::set(self::KEY_NAME, $key);
        }
        return $key;
    }

    private static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
