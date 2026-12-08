<?php

namespace TornadoEngine\Broker;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use TornadoEngine\Broker\Models\Person;

/**
 * Takes the people out of text before Claude sees it: every value in the broker's directory
 * becomes a pseudonym, then a safety net catches what the directory doesn't know about.
 */
class Filter
{
    /** Pseudonyms and placeholders the filter writes; the safety net leaves them alone. */
    public const WRITTEN = '/p-[0-9a-f]{10}@[a-z0-9-]+|\[(?:name|given|family|id|email|phone) (?:p-[0-9a-f]{10}(?:-[0-9a-f]{4})?|v-[0-9a-f]{10})\]/';

    /** A value more people share than this doesn't identify anyone (for example "student" as an ID type), so it's left alone. */
    public const SHARED_LIMIT = 25;

    /** Phone numbers: (614) 555-0199, 614-555-0199, 614.555.0199, +1 614 555 0199, and international ones with a +. */
    private const PHONE = '/(?<![\w-])(?:\+\d{1,3}[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}(?![\w-])|(?<![\w-])\+\d[\d\s().-]{7,}\d(?![\w-])/';

    /** @var array<string, string>|null exact value => replacement */
    private ?array $exact = null;

    /** @var array<string, string>|null lower-case name (full, given or family) => replacement, matched as whole words (see wordFor) */
    private ?array $words = null;

    /** @var array<string, string>|null */
    private ?array $joined = null;

    public function apply(string $text, bool $sync = true): string
    {
        if ($text === '') {
            return $text;
        }

        // Pick up anyone added or changed since the broker last looked; if that fails, nothing passes.
        if ($sync) {
            $this->sync();
        }

        $this->load();

        // Whole values only: an ID inside a longer word or number is a different thing.
        foreach (array_chunk($this->exact, 300, true) as $chunk) {
            $pattern = '/'.implode('|', array_map(fn ($v) => self::whole((string) $v), array_keys($chunk))).'/u';
            $text = preg_replace_callback($pattern, fn ($m) => $this->exact[$m[0]] ?? $m[0], $text) ?? $text;
        }

        foreach (array_chunk($this->words, 300, true) as $chunk) {
            $pattern = '/(?<![\w@.-])(?:'.implode('|', array_map(fn ($w) => preg_quote($w, '/'), array_keys($chunk))).')(?![\w@-])/iu';
            $text = preg_replace_callback($pattern, function ($m) {
                return $this->wordFor($m[0]) ?? $m[0];
            }, $text) ?? $text;
        }

        return $this->safetyNet($text);
    }

    /**
     * Forget the loaded directory, after a refresh.
     */
    /** Picks up anyone added or changed since the broker last looked; if that fails, nothing passes. */
    public function sync(): void
    {
        try {
            app(Directory::class)->syncIfChanged();
        } catch (BrokerException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw new BrokerException(__('The broker couldn\'t update who gets pseudonyms, so nothing was passed to Claude.'));
        }
    }

    public function forget(): void
    {
        $this->exact = $this->words = $this->fuzzy = $this->joined = null;
    }

    /** Characters OCR mixes up, each mapped to one stand-in (and letter pairs read as one letter). */
    private const CONFUSED = ['rn' => 'm', 'vv' => 'w', 'cl' => 'd', '0' => 'o', '1' => 'l', 'i' => 'l', '|' => 'l', '!' => 'l', '5' => 's', '$' => 's', '8' => 'b', '2' => 'z', '6' => 'g', '@' => 'a'];

    /** @var array<int, list<string>>|null name parts by length, with confused characters swapped */
    private ?array $fuzzy = null;

    /**
     * Whether a word (read by OCR, say) looks like a name part the broker knows, allowing for misreads:
     * confused characters (0 and O, 1 and l, rn and m…) and a letter or two wrong.
     */
    public function resemblesName(string $word): bool
    {
        $word = self::confused($word);
        $length = strlen($word);
        if ($length < 4) {
            return false;
        }
        $this->loadFuzzy();
        $allowed = $length >= 8 ? 2 : 1;
        for ($other = $length - $allowed; $other <= $length + $allowed; $other++) {
            foreach ($this->fuzzy[$other] ?? [] as $name) {
                if (levenshtein($word, $name) <= ($length <= 4 ? 0 : $allowed)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function confused(string $text): string
    {
        $text = mb_strtolower(Str::ascii($text));
        $text = preg_replace('/[^a-z0-9|!$@]/', '', $text) ?? '';

        return strtr($text, self::CONFUSED);
    }

    private function loadFuzzy(): void
    {
        if ($this->fuzzy !== null) {
            return;
        }
        $this->load();
        $fuzzy = [];
        foreach (array_keys($this->words) as $name) {
            foreach (preg_split('/[\s\-\']+/u', $name) as $part) {
                $part = self::confused($part);
                if (strlen($part) >= 4) {
                    $fuzzy[strlen($part)][$part] = $part;
                }
            }
        }
        $this->fuzzy = array_map('array_values', $fuzzy);
    }

    /**
     * A file's name. Names in it are replaced however they're joined (braxton.jpg, braxton_brann.png,
     * BraxtonBrann.pdf): underscores, dots and hyphens, and capitalized words run together.
     */
    public function applyToFilename(string $name, bool $sync = true): string
    {
        if ($sync) {
            $this->sync();
        }
        $this->load();
        $joined = $this->joined();

        // A full name with underscores, dots or hyphens between its parts, in any case: will_smith is Will Smith.
        $full = array_filter($this->words, fn ($replacement, $key) => str_starts_with($replacement, '[name ') && str_contains($key, ' '), ARRAY_FILTER_USE_BOTH);
        foreach (array_chunk($full, 300, true) as $chunk) {
            $pattern = '/(?<![\pL@])(?:'.implode('|', array_map(fn ($key) => str_replace(' ', '[\s_.-]+', preg_quote($key, '/')), array_keys($chunk))).')(?![\pL@])/iu';
            $name = preg_replace_callback($pattern, fn ($m) => $full[mb_strtolower(preg_replace('/[\s_.-]+/u', ' ', $m[0]))] ?? $m[0], $name) ?? $name;
        }
        $name = $this->apply($name, sync: false);

        $parts = preg_split(self::WRITTEN, $name, -1, PREG_SPLIT_OFFSET_CAPTURE);
        $out = '';
        $last = 0;
        foreach ($parts as [$original, $offset]) {
            $part = preg_replace_callback('/\pL+/u', function ($m) use ($joined) {
                if (($replacement = $this->wordFor($m[0]) ?? $joined[mb_strtolower($m[0])] ?? null) !== null) {
                    return $replacement;
                }

                // Capitalized words run together: BraxtonBrann is Braxton and Brann.
                return preg_replace_callback('/\p{Lu}+(?=\p{Lu}\p{Ll})|\p{Lu}?\p{Ll}+|\p{Lu}+/u',
                    fn ($p) => $this->wordFor($p[0]) ?? $p[0], $m[0]) ?? $m[0];
            }, $original) ?? $original;
            $out .= substr($name, $last, $offset - $last).$part;
            $last = $offset + strlen($original);
        }

        return $out.substr($name, $last);
    }

    /**
     * What a name in the text becomes, or null to leave it. Full names in any case. A first or last name on its own
     * too, unless it's written in lower case and is also an everyday word (resources/common-words.txt), so "will",
     * "may" and "the king" stay while "braxton", "Will" and "KING" are replaced.
     */
    private function wordFor(string $match): ?string
    {
        $key = mb_strtolower($match);
        $replacement = $this->words[$key] ?? null;
        if ($replacement === null || str_starts_with($replacement, '[name ')) {
            return $replacement;
        }

        return mb_substr($match, 0, 1) !== mb_strtoupper(mb_substr($match, 0, 1)) && isset(self::commonWords()[$key]) ? null : $replacement;
    }

    /** @return array<string, true> */
    private static function commonWords(): array
    {
        static $words = null;

        return $words ??= array_fill_keys(array_filter(array_map('trim', file(dirname(__DIR__).'/resources/common-words.txt') ?: []),
            fn ($line) => $line !== '' && ! str_starts_with($line, '#')), true);
    }

    /** @return array<string, string> full names with the spaces and hyphens taken out (braxtonbrann) => replacement */
    private function joined(): array
    {
        if ($this->joined === null) {
            $this->joined = [];
            foreach ($this->words as $key => $replacement) {
                $together = preg_replace('/\PL+/u', '', $key) ?? $key;
                if ($together !== $key && $together !== '' && ! isset($this->words[$together])) {
                    $this->joined[$together] = $replacement;
                }
            }
        }

        return $this->joined;
    }

    private function safetyNet(string $text): string
    {
        // Only the parts between pseudonyms the filter already wrote.
        $parts = preg_split(self::WRITTEN, $text, -1, PREG_SPLIT_OFFSET_CAPTURE);
        $out = '';
        $last = 0;
        foreach ($parts as [$part, $offset]) {
            $out .= substr($text, $last, $offset - $last).$this->scrub($part);
            $last = $offset + strlen($part);
        }

        return $out.substr($text, $last);
    }

    /** A value as a pattern that only matches it whole: digits not inside a longer number, letters not inside a longer word. */
    private static function whole(string $value): string
    {
        $edge = fn (string $char) => match (true) {
            ctype_digit($char) => '0-9',
            ctype_alpha($char) => 'A-Za-z',
            default => null,
        };
        $before = $edge($value[0]);
        $after = $edge(substr($value, -1));

        return ($before ? "(?<![{$before}])" : '').preg_quote($value, '/').($after ? "(?![{$after}])" : '');
    }

    private function scrub(string $text): string
    {
        return preg_replace_callback(self::PHONE, fn ($m) => Value::placeholder($m[0], 'phone'), $text) ?? $text;
    }

    private function load(): void
    {
        if ($this->exact !== null) {
            return;
        }
        // Built once per change to the directory (a refresh, or people added or renamed), not on every request.
        $cacheKey = 'broker.filter.'.md5(Setting::get('broker.refreshed_at').'|'.Setting::get('broker.signature').'|'.Person::max('updated_at').'|'.Person::count());
        if (is_array($cached = Cache::get($cacheKey))) {
            [$this->exact, $this->words] = $cached;

            return;
        }

        // Who has each value, to tell one person's value from one many share.
        $owners = [];
        $people = [];
        foreach (Person::query()->select(['kind', 'email', 'pseudonym', 'values'])->cursor() as $person) {
            $people[$person->pseudonym] = $person;
            foreach ($person->values as [$value, $label]) {
                $key = in_array($label, ['name', 'given', 'family'], true) ? mb_strtolower($value) : ($label === 'email' ? strtolower($value) : $value);
                $owners[$label === 'email' ? 'email' : (in_array($label, ['name', 'given', 'family'], true) ? 'word' : 'id')][$key][$person->pseudonym] = [$value, $label];
            }
        }

        // Names of people who aren't given a pseudonym (staff, say). A name part one of them shares with someone who is
        // gets the shared placeholder, so "Dylan" in "Dylan Banta" (staff) isn't taken for the one student named Dylan.
        $others = [];
        $known = [];
        foreach ($people as $person) {
            $known[strtolower($person->email)] = true;
        }
        foreach (User::query()->select(['name', 'email'])->cursor() as $user) {
            if (isset($known[strtolower((string) $user->email)]) || trim((string) $user->name) === '') {
                continue;
            }
            $name = mb_strtolower(trim((string) $user->name));
            $others[$name] = true;
            foreach (preg_split('/\s+/u', $name) as $part) {
                $others[$part] = true;
            }
        }

        $exact = [];
        $words = [];
        $shared = [];
        foreach ($owners['email'] ?? [] as $key => $who) {
            [$value] = reset($who);
            if (count($who) === 1) {
                // Their main address becomes their pseudonym; other addresses (aliases) a placeholder that turns back into them.
                $owner = $people[array_key_first($who)];
                $replacement = strtolower($owner->email) === $key ? $owner->address() : '[email '.$owner->pseudonym.'-'.Value::short($key).']';
            } else {
                $replacement = Value::token($value, 'id');
                $shared[] = [$value, 'id'];
            }
            $exact[$value] = $replacement;
            $exact[$key] = $replacement;
        }
        foreach ($owners['word'] ?? [] as $key => $who) {
            [$value, $label] = reset($who);
            if (count($who) === 1 && ! isset($others[$key])) {
                // Someone with two values for one part (a hyphenated family name and a short one) gets a code for each.
                $owner = $people[array_key_first($who)];
                $several = count(array_unique(array_map(fn ($v) => mb_strtolower($v[0]), array_filter($owner->values, fn ($v) => $v[1] === $label)))) > 1;
                $words[$key] = "[{$label} ".$owner->pseudonym.($several ? '-'.Value::short($key) : '').']';
            } else {
                $words[$key] = Value::token($value, $label);
                $shared[] = [$value, $label];
            }
        }
        foreach ($owners['id'] ?? [] as $key => $who) {
            $value = (string) $key;
            if (count($who) > self::SHARED_LIMIT || mb_strlen($value) < 3) {
                continue;
            }
            if (count($who) === 1) {
                $exact[$value] = '[id '.array_key_first($who).'-'.Value::short($value).']';
            } else {
                $exact[$value] = Value::token($value, 'id');
                $shared[] = [$value, 'id'];
            }
        }
        // Shared values are kept (encrypted) so their placeholders can be turned back into them.
        Value::remember($shared);

        uksort($exact, fn ($a, $b) => mb_strlen((string) $b) <=> mb_strlen((string) $a));
        uksort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $this->exact = $exact;
        $this->words = $words;
        Cache::put($cacheKey, [$exact, $words], now()->addDay());
    }
}
