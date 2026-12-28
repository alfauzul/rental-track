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
 * opens fast. Only signed-in people can open them. A card can carry a file, such as a memo (update-123): it opens when someone
 * taps the card, and is kept the same way.
 *
 * @phpstan-type CardFile array{key: string, name: string, ext: string, size: int, drive?: string}
 * @phpstan-type Card array{id: string, title: string, mime: string, from: ?string, until: ?string, by: string, at: string, drive?: string, file?: CardFile}
 */
class HomeCards
{
    public const SETTING = 'home_cards';

    public const MAX = 20;

    private const EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /** What can be attached to a card, and the type it is sent with. */
    public const FILE_TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'ppt' => 'application/vnd.ms-powerpoint',
    ];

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

    public static function add(UploadedFile $file, string $title, ?string $from, ?string $until, string $by, ?UploadedFile $attach = null): void
    {
        $mime = (string) $file->getMimeType();
        $card = ['id' => Str::lower(Str::random(20)), 'title' => $title, 'mime' => $mime, 'from' => $from, 'until' => $until,
            'by' => $by, 'at' => now()->toDateTimeString()];
        File::ensureDirectoryExists(dirname(self::path($card)));
        $file->move(dirname(self::path($card)), basename(self::path($card)));
        if ($attach) {
            $card['file'] = self::keep($card['id'], $attach);
        }
        self::save([$card, ...self::all()], $by);
        ServerFiles::trySend('card', $card['id']);
    }

    /** Whether the name's ending is allowed and the content really is that kind of file. */
    public static function fits(UploadedFile $file): bool
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $mime = self::FILE_TYPES[$ext] ?? null;
        if ($mime === null) {
            return false;
        }
        if ($ext === 'pdf' || str_starts_with($mime, 'image/')) {
            return $file->getMimeType() === $mime;
        }
        $start = (string) file_get_contents($file->getRealPath(), false, null, 0, 4); // Office: a zip, or the old binary format

        return $start === (strlen($ext) === 4 ? "PK\x03\x04" : "\xD0\xCF\x11\xE0");
    }

    /** Saves an attached file on the server. @return CardFile */
    private static function keep(string $id, UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        $info = ['key' => Str::lower(Str::random(12)), 'name' => Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 100, '').'.'.$ext,
            'ext' => $ext, 'size' => (int) $file->getSize()];
        $path = self::filePath(['id' => $id, 'file' => $info]);
        File::ensureDirectoryExists(dirname($path));
        $file->move(dirname($path), basename($path));

        return $info;
    }

    /** Attaches a file to the card in place of the one it had; null takes the file off. */
    public static function attach(string $id, ?UploadedFile $file, string $by): void
    {
        $old = self::find($id);
        if (! $old) {
            return;
        }
        $info = $file ? self::keep($id, $file) : null;
        self::save(array_map(fn ($c) => $c['id'] === $id ? array_filter(['file' => $info] + $c, fn ($v, $k) => $k !== 'file' || $v, ARRAY_FILTER_USE_BOTH) : $c, self::all()), $by);
        self::discardFile($old);
        if ($info) {
            ServerFiles::trySend('card', $id);
        }
    }

    /** Puts the card's picture and its attached file on Drive; the copies on the server stay. */
    public static function toDrive(string $id): void
    {
        $card = self::find($id);
        if ($card && empty($card['drive'])) {
            self::cardToDrive($id, $card);
        }
        if (! empty($card['file']) && empty($card['file']['drive'])) {
            self::fileToDrive($id, $card);
        }
    }

    /** Something of this card is not on Drive yet. @param Card $card */
    public static function waits(array $card): bool
    {
        return empty($card['drive']) || (! empty($card['file']) && empty($card['file']['drive']));
    }

    /** @param Card $card */
    private static function fileToDrive(string $id, array $card): void
    {
        $file = $card['file'];
        if (! is_file(self::filePath($card))) {
            throw new RuntimeException('the file attached to "'.$card['title'].'" is no longer on the server. Attach it again.');
        }
        $drive = GoogleDrive::uploadFile(self::filePath($card), $card['title'].' - '.$file['name'], self::FILE_TYPES[$file['ext']], GoogleDrive::path(['Home cards']));
        Settings::flush();
        if ((self::find($id)['file']['key'] ?? null) !== $file['key']) { // removed or replaced meanwhile
            GoogleDrive::trash($drive);

            return;
        }
        self::save(array_map(fn ($c) => $c['id'] === $id ? ['file' => $file + ['drive' => $drive]] + $c : $c, self::all()), $card['by']);
    }

    /** @param Card $card */
    private static function cardToDrive(string $id, array $card): void
    {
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
        return self::fetch(self::path($card), $card['drive'] ?? null);
    }

    /** The same for the attached file. @param Card $card */
    public static function attachment(array $card): ?string
    {
        return empty($card['file']) ? null : self::fetch(self::filePath($card), $card['file']['drive'] ?? null);
    }

    private static function fetch(string $path, ?string $drive): ?string
    {
        if (! is_file($path) && $drive && GoogleDrive::connected()) {
            try {
                $bytes = GoogleDrive::content($drive);
                File::ensureDirectoryExists(dirname($path));
                File::replace($path, $bytes);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return is_file($path) ? $path : null;
    }

    /** Deletes the card's attached file, if it has one. @param Card $card */
    private static function discardFile(array $card): void
    {
        if (! empty($card['file'])) {
            self::discard(self::filePath($card), $card['file']['drive'] ?? null);
        }
    }

    private static function discard(string $path, ?string $drive): void
    {
        File::delete($path);
        if ($drive && GoogleDrive::connected()) {
            try {
                GoogleDrive::trash($drive);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /** Takes the card off Home and deletes its files (Drive keeps them in the bin for 30 days). @param Card $card */
    public static function remove(array $card, string $by): void
    {
        self::save(array_values(array_filter(self::all(), fn ($c) => $c['id'] !== $card['id'])), $by);
        self::discard(self::path($card), $card['drive'] ?? null);
        self::discardFile($card);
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

    /** @param array{id: string, file: CardFile} $card */
    public static function filePath(array $card): string
    {
        return storage_path('app/home-cards/'.$card['id'].'-'.$card['file']['key'].'.'.$card['file']['ext']);
    }

    /**
     * The file that opens when someone taps the card: the attached one, else the card itself when it is a PDF; null = only the picture.
     *
     * @param  Card  $card
     * @return array{url: string, download: string, name: string, kind: 'pdf'|'image'|'other', size: ?string}|null
     */
    public static function opens(array $card): ?array
    {
        if (empty($card['file'])) {
            return ! self::isPdf($card) ? null : ['url' => route('cards.show', $card['id']), 'download' => route('cards.show', [$card['id'], 'download' => 1]),
                'name' => $card['title'].'.pdf', 'kind' => 'pdf', 'size' => null];
        }
        ['key' => $key, 'name' => $name, 'ext' => $ext, 'size' => $size] = $card['file'];
        $mime = self::FILE_TYPES[$ext];

        return ['url' => route('cards.file', [$card['id'], $key]), 'download' => route('cards.file', [$card['id'], $key, 'download' => 1]), 'name' => $name,
            'kind' => $ext === 'pdf' ? 'pdf' : (str_starts_with($mime, 'image/') ? 'image' : 'other'),
            'size' => $size >= 1048576 ? round($size / 1048576, 1).' MB' : max(1, (int) round($size / 1024)).' KB'];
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

    /** What one form may send in all, in MB (the server's post_max_size). */
    public static function maxPostMb(): float
    {
        $bytes = ini_parse_quantity((string) ini_get('post_max_size'));

        return $bytes > 0 ? round($bytes / 1048576 - 0.1, 1) : 1000;
    }

    /** @param list<Card> $cards */
    private static function save(array $cards, string $by): void
    {
        Settings::set(self::SETTING, json_encode($cards, JSON_UNESCAPED_UNICODE), $by);
    }
}
