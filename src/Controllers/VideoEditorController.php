<?php

declare(strict_types=1);

namespace App\Controllers;

use App\App;
use App\Auth;
use App\Http\Request;
use App\Http\Response;
use App\Repo\Segments;
use App\Repo\VideoLangs;
use App\Repo\Videos;
use App\Subtitles;
use App\TargetLangs;
use App\VideoEditorLink;

/**
 * 「動画編集ツールで開く」。動画と、できあがった字幕を編集ツールへ渡す。
 */
final class VideoEditorController
{
    /** ボタンの行き先: 受け渡し券を作り、編集ツールを開く */
    public function open(Request $request, array $params): void
    {
        $videoId = (int) $params['id'];
        $v = Videos::find($videoId);
        if (!$v) {
            Response::notFound('動画が見つかりません');
            return;
        }
        if (VideoEditorLink::editorUrl() === '') {
            Response::error('動画編集ツールのアドレスがまだ設定されていません。設定ページの「動画編集ツール」に入れてください。', 409);
            return;
        }
        if (empty($v['file_path']) || !is_file(App::storagePath((string) $v['file_path']))) {
            Response::error('この動画にはまだ動画ファイルがありません。', 409);
            return;
        }
        $lang = VideoLangs::resolve($videoId, (string) $request->input('lang', ''));
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        Response::redirect(VideoEditorLink::openUrl(
            Auth::origin() . url('/handover/' . VideoEditorLink::issue($videoId, $lang))
        ));
    }

    /** 編集ツールが読む内容: 題名、動画の情報、できあがった字幕 */
    public function info(Request $request, array $params): void
    {
        [$v, $lang] = $this->ticket($params);
        if ($v === null) {
            return;
        }
        $videoId = (int) $v['id'];
        $path = App::storagePath((string) $v['file_path']);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'mp4';
        $title = trim((string) $v['title']) !== '' ? trim((string) $v['title']) : 'video_' . $videoId;
        $w = (int) ($v['video_width'] ?? 0);
        $h = (int) ($v['video_height'] ?? 0);
        $segments = Segments::forVideo($videoId, $lang);
        $maxChars = $w > 0 && $h > 0 ? Subtitles::maxLineChars($w, $h) : Subtitles::maxLineChars();

        // start〜end は話している時間（カットの判断用）、until は字幕を出しておく終わり（プレビュー・焼き込みと同じ）
        $spoken = [];
        foreach ($segments as $s) {
            $start = (int) $s['start_ms'];
            $spoken[$start . "\n" . Subtitles::displayText($s)] = max($start + 200, (int) $s['end_ms']);
        }
        $cues = [];
        foreach (Subtitles::timedCues($segments, $maxChars) as $c) {
            $cues[] = [
                'start' => $c['start'] / 1000,
                'end'   => ($spoken[$c['start'] . "\n" . $c['text']] ?? $c['end']) / 1000,
                'until' => $c['end'] / 1000,
                'text'  => $c['text'],
            ];
        }
        header('Cache-Control: no-store');
        Response::json([
            'format'     => 'subtitlesmith-handover',
            'version'    => 1,
            'id'         => $videoId,
            'title'      => $title,
            'language'   => TargetLangs::vttTag($lang),
            'langLabel'  => TargetLangs::label($lang),
            'durationMs' => (int) ($v['duration_ms'] ?? 0),
            'video'      => [
                'name' => $title . '.' . $ext,
                'size' => (int) filesize($path),
            ],
            'cues'       => $cues,
        ]);
    }

    /** 動画ファイル本体（字幕なし）。編集ツールは少しずつ（Range）取りに来る */
    public function video(Request $request, array $params): void
    {
        [$v] = $this->ticket($params);
        if ($v === null) {
            return;
        }
        header('Cache-Control: private, no-store');
        Response::file(App::storagePath((string) $v['file_path']));
    }

    public function preflight(Request $request, array $params): void
    {
        self::corsHeaders();
        header('Access-Control-Allow-Methods: GET');
        header('Access-Control-Allow-Headers: Range');
        header('Access-Control-Max-Age: 7200');
        http_response_code(204);
    }

    /** @return array{0:?array,1:string} 券を確かめ、だめなら返事を出して null を返す */
    private function ticket(array $params): array
    {
        self::corsHeaders();
        // Cookie を使わない番地なので、空のセッションを1回ごとに残さない
        if (session_status() === PHP_SESSION_ACTIVE && !Auth::check()) {
            session_destroy();
            header_remove('Set-Cookie');
        } elseif (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $ticket = VideoEditorLink::read((string) $params['ticket']);
        if ($ticket === null) {
            Response::json(['error' => 'expired', 'message' => '受け渡しの期限が切れました。字幕ツールでもう一度「動画編集ツールで開く」を押してください。'], 403);
            return [null, ''];
        }
        $v = Videos::find($ticket['v']);
        if (!$v || empty($v['file_path']) || !is_file(App::storagePath((string) $v['file_path']))) {
            Response::json(['error' => 'not_found', 'message' => '字幕ツールにこの動画がありません。'], 404);
            return [null, ''];
        }
        return [$v, $ticket['l']];
    }

    private static function corsHeaders(): void
    {
        $origin = VideoEditorLink::editorOrigin();
        header('Vary: Origin');
        if ($origin !== '' && strcasecmp($origin, (string) ($_SERVER['HTTP_ORIGIN'] ?? '')) === 0) {
            header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_ORIGIN']);
            header('Access-Control-Expose-Headers: Content-Range, Content-Length, Accept-Ranges');
        }
        header('Cross-Origin-Resource-Policy: cross-origin');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
    }
}
