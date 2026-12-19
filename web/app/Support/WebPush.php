<?php

namespace App\Support;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Phone and computer alerts (Web Push), with no extra libraries and no background worker:
 * VAPID sign-in to the push service (RFC 8292) and payload encryption aes128gcm (RFC 8291),
 * done with PHP's own openssl. The VAPID key pair is made on first use and kept in app_settings.
 */
class WebPush
{
    private const SPKI_P256 = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** The browser needs this (base64url, 65 bytes uncompressed point) to subscribe. */
    public static function publicKey(): string
    {
        return self::keys()['public'];
    }

    /** @return array{public: string, private: string} public base64url, private PEM */
    private static function keys(): array
    {
        $pub = Settings::get('push_vapid_public');
        $priv = Settings::get('push_vapid_private');
        if ($pub && $priv) {
            return ['public' => $pub, 'private' => Crypt::decryptString($priv)];
        }
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($key, $pem);
        $pub = self::b64(self::rawPublic($key));
        Settings::set('push_vapid_private', Crypt::encryptString($pem), 'system');
        Settings::set('push_vapid_public', $pub, 'system');

        return ['public' => $pub, 'private' => $pem];
    }

    /**
     * Sends one message to many subscriptions at once. Subscriptions the push service says are gone
     * (404/410: app removed, alerts blocked) are deleted. Returns how many were accepted.
     *
     * @param  iterable<object{id:int, endpoint:string, p256dh:string, auth:string}>  $subs
     */
    public static function send(iterable $subs, array $message, ?string $topic = null): int
    {
        $subs = collect($subs)->values();
        if ($subs->isEmpty()) {
            return 0;
        }
        $keys = self::keys();
        $payload = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $requests = [];
        foreach ($subs as $i => $s) {
            try {
                $requests[$i] = [
                    'url' => $s->endpoint,
                    'body' => self::encrypt($payload, self::unb64($s->p256dh), self::unb64($s->auth)),
                    'headers' => array_filter([
                        'Authorization' => 'vapid t='.self::jwt($s->endpoint, $keys['private']).', k='.$keys['public'],
                        'Content-Encoding' => 'aes128gcm',
                        'Content-Type' => 'application/octet-stream',
                        'TTL' => '86400',
                        'Urgency' => 'normal',
                        'Topic' => $topic ? substr(preg_replace('/[^A-Za-z0-9_-]/', '', $topic), 0, 32) : null,
                    ]),
                ];
            } catch (\Throwable $e) {
                Log::warning('Push: bad subscription '.$s->id.': '.$e->getMessage());
                DB::table('push_subscriptions')->where('id', $s->id)->delete();
            }
        }
        if (! $requests) {
            return 0;
        }

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn ($i, $r) => $pool->as((string) $i)->timeout(10)->withHeaders($r['headers'])
                ->withBody($r['body'], 'application/octet-stream')->post($r['url']),
            array_keys($requests), $requests,
        ));

        $ok = 0;
        foreach ($requests as $i => $r) {
            $res = $responses[(string) $i] ?? null;
            $sub = $subs[$i];
            if ($res instanceof \Illuminate\Http\Client\Response && $res->successful()) {
                $ok++;
                DB::table('push_subscriptions')->where('id', $sub->id)->update(['last_used_at' => now()]);
            } elseif ($res instanceof \Illuminate\Http\Client\Response && in_array($res->status(), [404, 410], true)) {
                DB::table('push_subscriptions')->where('id', $sub->id)->delete();
            } else {
                $why = $res instanceof \Illuminate\Http\Client\Response ? $res->status().' '.substr($res->body(), 0, 200) : (is_object($res) ? get_class($res) : 'no answer');
                Log::warning('Push: not delivered to subscription '.$sub->id.': '.$why);
            }
        }

        return $ok;
    }

    /** RFC 8291 aes128gcm: one record, our key id is the one-time public key. */
    public static function encrypt(string $payload, string $uaPublic, string $authSecret): string
    {
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04" || strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Subscription keys are not valid.');
        }
        $local = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $asPublic = self::rawPublic($local);
        $peer = openssl_pkey_get_public(self::pem($uaPublic));
        $shared = openssl_pkey_derive($peer, $local, 32);
        if ($shared === false) {
            throw new \RuntimeException('Key agreement failed.');
        }
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $cipher = openssl_encrypt($payload."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    /** VAPID token for the push service's origin, valid 12 hours. */
    private static function jwt(string $endpoint, string $privatePem): string
    {
        $p = parse_url($endpoint);
        $aud = $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        $from = config('mail.from.address') ?: 'noreply@boom-lift.com.my';
        $input = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'
            .self::b64(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:'.$from]));
        openssl_sign($input, $der, $privatePem, OPENSSL_ALGO_SHA256);

        return $input.'.'.self::b64(self::derToRaw($der));
    }

    /** ECDSA signature: ASN.1 SEQUENCE{INTEGER r, INTEGER s} -> r || s, 32 bytes each. */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) {
            $pos += ord($der[1]) & 0x7F;
        }
        $out = '';
        for ($k = 0; $k < 2; $k++) {
            $len = ord($der[$pos + 1]);
            $int = substr($der, $pos + 2, $len);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $len;
        }

        return $out;
    }

    private static function rawPublic($key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function pem(string $raw): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::SPKI_P256).$raw), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    public static function b64(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'), true);
    }
}
