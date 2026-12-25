<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The announcement cards under the figures on Home: greetings, safety sharing, memos (update-97).
 * The list is one app_settings value, in the order shown (a new card goes first, admins can move it: update-98); the files are on
 * Google Drive in Rental Track / Home cards (update-101), with a copy in storage/app/home-cards, outside the website, so Home
 * opens fast. Only signed-in people can open them.
 *
 * @phpstan-type Card array{id: string, title: string, mime: string, from: ?string, until: ?string, by: string, at: string, drive?: string}
 */
class HomeCards
{
    public const SETTING = 'home_cards';

    public const MAX = 20;

    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /** Every card, also those not showing today. @return list<Card> */
    public static function all(): array
    {
        $cards = json_decode((string) Settings::get(self::SETTING), true);

        return is_array($cards) ? array_values($cards) : [];
    }

    /** The cards to show on Home today. @return list<Card> */
    public static function showing(): array
    {
        return array_values(array_filter(self::all(), fn ($c) => self::state($c) === 'showing'));
    }

    /** @param Card $card @return 'showing'|'later'|'ended' */
    public static function state(array $card): string
    {
        $today = now()->toDateString();

        return match (true) {
            $card['until'] && $card['until'] < $today => 'ended',
            $card['from'] && $card['from'] > $today => 'later',
            default => 'showing',
        };
    }

    /** @return Card|null */
    public static function find(string $id): ?array
    {
        return collect(self::all())->firstWhere('id', $id);
    }

    public static function add(UploadedFile $file, string $title, ?string $from, ?string $until, string $by): void
    {
        $mime = (string) $file->getMimeType();
        $card = ['id' => Str::lower(Str::random(20)), 'title' => $title, 'mime' => $mime, 'from' => $from, 'until' => $until,
            'by' => $by, 'at' => now()->toDateTimeString()];
        File::ensureDirectoryExists(dirname(self::path($card)));
        $file->move(dirname(self::path($card)), basename(self::path($card)));
        self::save([$card, ...self::all()], $by);
        ServerFiles::trySend('card', $card['id']);
    }

    /** Puts the card's file on Drive; the copy on the server stays. */
    public static function toDrive(string $id): void
    {
        $card = self::find($id);
        if (! $card || ! empty($card['drive'])) {
            return;
        }
        if (! is_file(self::path($card))) {
            throw new RuntimeException('the file of "'.$card['title'].'" is no longer on the server. Remove the card and add it again.');
        }
        $drive = GoogleDrive::uploadFile(self::path($card), $card['title'].'.'.self::EXT[$card['mime']], $card['mime'], GoogleDrive::path(['Home cards']));
        Settings::flush(); // the upload took a while: the list may have changed
        if (! self::find($id)) {
            GoogleDrive::trash($drive);

            return;
        }
        self::save(array_map(fn ($c) => $c['id'] === $id ? $c + ['drive' => $drive] : $c, self::all()), $card['by']);
    }

    /** The card's file on the server, fetched again from Drive when it is gone; null when it is nowhere. @param Card $card */
    public static function file(array $card): ?string
    {
        $path = self::path($card);
        if (! is_file($path) && ! empty($card['drive']) && GoogleDrive::connected()) {
            try {
                $bytes = GoogleDrive::content($card['drive']);
                File::ensureDirectoryExists(dirname($path));
                File::replace($path, $bytes);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return is_file($path) ? $path : null;
    }

    /** Takes the card off Home and deletes its file (Drive keeps it in the bin for 30 days). @param Card $card */
    public static function remove(array $card, string $by): void
    {
        self::save(array_values(array_filter(self::all(), fn ($c) => $c['id'] !== $card['id'])), $by);
        File::delete(self::path($card));
        if (! empty($card['drive']) && GoogleDrive::connected()) {
            try {
                GoogleDrive::trash($card['drive']);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Moves the card one place towards the front ($step -1) or the back (1); nothing happens at either end. */
    public static function move(string $id, int $step, string $by): void
    {
        $cards = self::all();
        $at = array_search($id, array_column($cards, 'id'), true);
        if ($at === false || ! isset($cards[$at + $step])) {
            return;
        }
        [$cards[$at], $cards[$at + $step]] = [$cards[$at + $step], $cards[$at]];
        self::save($cards, $by);
    }

    /** @param Card $card */
    public static function path(array $card): string
    {
        return storage_path('app/home-cards/'.$card['id'].'.'.self::EXT[$card['mime']]);
    }

    /** @param Card $card */
    public static function isPdf(array $card): bool
    {
        return $card['mime'] === 'application/pdf';
    }

    /** Biggest upload in MB: 10, or less when the server's own limit is lower. */
    public static function maxMb(): int
    {
        return max(1, min(10, (int) floor(UploadedFile::getMaxFilesize() / 1048576)));
    }

    /** @param list<Card> $cards */
    private static function save(array $cards, string $by): void
    {
        Settings::set(self::SETTING, json_encode($cards, JSON_UNESCAPED_UNICODE), $by);
    }
}
