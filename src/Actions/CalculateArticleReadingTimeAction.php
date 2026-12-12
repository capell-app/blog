<?php

declare(strict_types=1);

namespace Capell\Blog\Actions;

use Capell\Blog\Models\Article;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Words and reading time of an article's body, for the editor sidebar and the list.
 *
 * It reads the article's first translation: the body is counted as plain text (tags and entities removed), and
 * the reading time is the word count at `WORDS_PER_MINUTE`, rounded up to a whole minute, never under one
 * once there is any text. A body with no words reads in zero minutes.
 */
final class CalculateArticleReadingTimeAction
{
    use AsFake;
    use AsObject;

    public const int WORDS_PER_MINUTE = 220;

    /**
     * @return array{words: int, minutes: int}
     */
    public function handle(Article $article): array
    {
        $translation = $article->translation()->first();
        $words = $translation instanceof Translation ? $this->wordCount($translation->content) : 0;

        return [
            'words' => $words,
            'minutes' => $words === 0 ? 0 : max(1, (int) ceil($words / self::WORDS_PER_MINUTE)),
        ];
    }

    private function wordCount(mixed $content): int
    {
        $text = html_entity_decode(strip_tags($this->text($content)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $words = preg_split('/[\s\x{00A0}]+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? 0 : count($words);
    }

    /** Block content is a list of blocks; only the text of `content` blocks is the body, as in the translation summary. */
    private function text(mixed $content): string
    {
        if (is_string($content)) {
            // Block content is stored as a JSON string; plain HTML is counted as it is.
            $decoded = str_starts_with(ltrim($content), '[') ? json_decode($content, true) : null;

            return is_array($decoded) ? $this->text($decoded) : $content;
        }

        if (! is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_string($block)) {
                $parts[] = $block;

                continue;
            }

            if (! is_array($block) || ($block['type'] ?? null) !== 'content') {
                continue;
            }

            $data = $block['data'] ?? null;
            $value = is_array($data) ? ($data['content'] ?? null) : ($block['content'] ?? null);
            $parts[] = is_string($value) ? $value : $this->text($value);
        }

        return implode(' ', $parts);
    }
}
