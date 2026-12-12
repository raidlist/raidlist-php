<?php

/*
 * Raidlist vote integration – one file, PHP 8.1+ with ext-curl, no framework. MIT license.
 * Docs: https://raidlist.eu/docs
 *
 *   $raidlist = new Raidlist\Raidlist(server: 'srv_…', secret: getenv('RAIDLIST_SECRET'));
 *   echo $raidlist->widget($userId, lang: 'de', theme: 'dark');                     // vote page
 *   $raidlist->voteRedirect($userId);  // vote.php for your own button: <a href="/vote.php">Vote</a>
 *   $raidlist->pingback(fn (string $account, string $voteId, array $vote) => giveVotePoints($account)); // pingback.php
 */

declare(strict_types=1);

namespace Raidlist;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class Raidlist
{
    private const SANDBOX = 'allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox';

    public function __construct(
        private readonly string $server,
        private readonly string $secret,
        private readonly ?string $apiKey = null,
        private readonly string $base = 'https://api.raidlist.eu',
        private readonly string $widgetUrl = 'https://raidlist.eu/widget/vote-v1.js',
        private readonly ?string $seenDir = null,
    ) {}

    /** Signed ticket for one player: "v1.{base64url(json)}.{hmac}". Valid for $ttl seconds (max. 1 hour). */
    public function ticket(string|int $account, int $ttl = 1800): string
    {
        $account = (string) $account;
        if ($account === '' || mb_strlen($account) > 128) {
            throw new InvalidArgumentException('Raidlist account must be 1–128 characters.');
        }
        $json = json_encode(['s' => $this->server, 'a' => $account, 'e' => time() + max(60, min($ttl, 3600))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        return 'v1.'.$payload.'.'.hash_hmac('sha256', 'v1.'.$payload, $this->secret);
    }

    /** Answers the current request with a fresh ticket for the signed-in player (for <raidlist-vote>, React, Vue). */
    public function ticketEndpoint(int|string|null $account): void
    {
        [$status, $json] = $this->ticketResponse($account);
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store, private');
        echo $json;
    }

    /** @return array{0: int, 1: string} HTTP status and JSON body of ticketEndpoint() */
    public function ticketResponse(int|string|null $account): array
    {
        return $account === null || $account === ''
            ? [401, '{"error":"not_signed_in"}']
            : [200, json_encode(['ticket' => $this->ticket($account)], JSON_THROW_ON_ERROR)];
    }

    /** Raidlist vote page for one player (your own button or link opens it as popup or tab). Theme: light, dark or auto. */
    public function voteUrl(string|int $account, string $lang = 'en', string $theme = 'auto'): string
    {
        $lang = $lang === 'de' ? 'de' : 'en';

        return rtrim($this->base, '/').'/v1/vote?ticket='.rawurlencode($this->ticket($account)).'&lang='.$lang
            .(in_array($theme, ['light', 'dark'], true) ? '&theme='.$theme : '');
    }

    /**
     * Answers the current request with a redirect to the Raidlist vote page for the signed-in player: the target of your own
     * vote button or link. Takes lang and theme from the query (?lang=de). Not signed in: redirect to $login, else 401.
     */
    public function voteRedirect(int|string|null $account, ?string $login = null): void
    {
        [$status, $location] = $this->voteResponse($account, (string) ($_GET['lang'] ?? 'en'), (string) ($_GET['theme'] ?? 'auto'), $login);
        http_response_code($status);
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        if ($location !== null) {
            header('Location: '.$location);
        } else {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Please sign in to vote.';
        }
    }

    /** @return array{0: int, 1: string|null} HTTP status and redirect target of voteRedirect() */
    public function voteResponse(int|string|null $account, string $lang = 'en', string $theme = 'auto', ?string $login = null): array
    {
        if ($account === null || $account === '') {
            return $login === null ? [401, null] : [302, $login];
        }

        return [302, $this->voteUrl($account, $lang, $theme)];
    }

    /** HTML for the vote page: web component plus an iframe for browsers without JavaScript. Theme: light, dark or auto (the player's system setting). */
    public function widget(string|int $account, string $lang = 'en', string $theme = 'auto'): string
    {
        $lang = $lang === 'de' ? 'de' : 'en';
        $theme = in_array($theme, ['light', 'dark'], true) ? $theme : null;
        $ticket = $this->ticket($account);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $base = rtrim($this->base, '/');
        $src = $base.'/v1/frame?ticket='.rawurlencode($ticket).'&lang='.$lang.($theme === null ? '' : '&theme='.$theme);
        $title = $lang === 'de' ? 'Für diesen Server voten' : 'Vote for this server';

        return '<script src="'.$e($this->widgetUrl).'" async></script>'
            .'<raidlist-vote ticket="'.$e($ticket).'" lang="'.$lang.'"'.($theme === null ? '' : ' theme="'.$theme.'"').($base === 'https://api.raidlist.eu' ? '' : ' base="'.$e($base).'"').'>'
            .'<noscript><iframe src="'.$e($src).'" title="'.$e($title).'" sandbox="'.self::SANDBOX.'" style="display:block;width:100%;border:0;height:190px"></iframe></noscript>'
            .'</raidlist-vote>';
    }

    /**
     * Handles the current request as Raidlist pingback and answers it. Calls $reward(account, voteId, vote) once per vote_id,
     * only for counted votes (and discounted ones if $rewardDiscounted). If $reward throws, Raidlist retries later.
     */
    public function pingback(callable $reward, bool $rewardDiscounted = false): void
    {
        [$status, $data] = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            ? $this->handle((string) file_get_contents('php://input'), (string) ($_SERVER['HTTP_RAIDLIST_SIGNATURE'] ?? ''), $reward, $rewardDiscounted)
            : [405, ['error' => 'method_not_allowed']];

        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data);
    }

    /**
     * Same as pingback() for frameworks with their own request/response objects: pass raw body and Raidlist-Signature header.
     *
     * @return array{0: int, 1: array<string, mixed>} HTTP status and JSON body to answer with
     */
    public function handle(string $body, string $signature, callable $reward, bool $rewardDiscounted = false): array
    {
        if (! self::verify($signature, $body, $this->secret)) {
            return [401, ['error' => 'invalid_signature']];
        }
        $event = json_decode($body, true);
        $vote = is_array($event) && is_array($event['data'] ?? null) ? $event['data'] : null;
        if (! is_array($event) || ! is_array($vote) || ! is_string($vote['vote_id'] ?? null) || ! is_string($vote['account'] ?? null)) {
            return [400, ['error' => 'invalid_body']];
        }
        $wanted = ($event['type'] ?? null) === 'vote.created'
            && (($vote['status'] ?? null) === 'counted' || ($rewardDiscounted && ($vote['status'] ?? null) === 'discounted'));
        if (! $wanted) {
            return [200, ['ok' => true, 'rewarded' => false]];
        }

        $marker = $this->marker($vote['vote_id']);
        $handle = @fopen($marker, 'x'); // atomic: only one request creates the marker
        if ($handle === false) {
            return [200, ['ok' => true, 'rewarded' => false, 'duplicate' => true]];
        }
        fclose($handle);

        try {
            $reward($vote['account'], $vote['vote_id'], $vote);
        } catch (Throwable) {
            @unlink($marker);

            return [500, ['error' => 'reward_failed']];
        }

        return [200, ['ok' => true, 'rewarded' => true]];
    }

    /** Checks a Raidlist-Signature header ("t=…,v1=…[,v1=…]", HMAC-SHA256 over "{t}.{body}"). One matching v1 is enough. */
    public static function verify(string $header, string $body, string $secret, int $tolerance = 300): bool
    {
        if ($secret === '' || preg_match('/^t=(\d+)((?:,v1=[a-f0-9]{64}){1,2})$/', $header, $m) !== 1 || abs(time() - (int) $m[1]) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$m[1]}.{$body}", $secret);
        preg_match_all('/v1=([a-f0-9]{64})/', $m[2], $sigs);
        foreach ($sigs[1] as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One of your votes, up to 7 days old (GET /v1/votes/{id}). Needs the API key. Retries 429 and 5xx.
     *
     * @return array<string, mixed>
     */
    public function lookup(string $voteId): array
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new RuntimeException('Raidlist lookup() needs an apiKey (rl_live_…).');
        }
        foreach ([1, 4, 16, 0] as $backoff) {
            $t = time();
            $ch = curl_init(rtrim($this->base, '/').'/v1/votes/'.rawurlencode($voteId));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HEADER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$this->apiKey, "X-Signature: t={$t},v1=".hash_hmac('sha256', "{$t}.", $this->secret), 'Accept: application/json', 'User-Agent: raidlist-php/1'],
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            curl_close($ch);

            if (($raw !== false && $status !== 429 && $status < 500) || $backoff === 0) {
                $json = is_string($raw) ? json_decode(substr($raw, $headerSize), true) : null;

                return is_array($json) ? $json : ['error' => ['code' => 'unavailable', 'message' => 'No answer from Raidlist.']];
            }
            preg_match('/^Retry-After:\s*(\d+)/mi', substr((string) $raw, 0, $headerSize), $m);
            sleep(min(60, max($backoff, (int) ($m[1] ?? 0))));
        }

        return ['error' => ['code' => 'unavailable', 'message' => 'No answer from Raidlist.']];
    }

    private function marker(string $voteId): string
    {
        $dir = $this->seenDir ?? sys_get_temp_dir().'/raidlist-votes';
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Raidlist cannot create {$dir}.");
        }
        if (random_int(1, 100) === 1) { // Raidlist retries for 24 h; markers older than 7 days are no longer needed
            foreach (glob($dir.'/*.seen') ?: [] as $old) {
                if (filemtime($old) < time() - 7 * 86400) {
                    @unlink($old);
                }
            }
        }

        return $dir.'/'.hash('sha256', $voteId).'.seen';
    }
}
