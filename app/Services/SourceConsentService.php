<?php

namespace App\Services;

use App\Models\Story;
use App\Models\StoryAddition;
use App\Models\StoryEdit;
use App\Models\User;

class SourceConsentService
{
    /**
     * Apply an editor's keep/remove decisions for the statements the AI introduced
     * beyond their notes. Removing a claim rewrites the article, so a claim that
     * cannot be found stays pending instead of being quietly accepted.
     *
     * @param  array<int, string>  $decisions  addition id => keep|remove
     * @return array{kept: int, removed: int, unresolved: array<int, string>}
     */
    public function resolve(Story $story, array $decisions, ?User $user = null): array
    {
        $kept = 0;
        $removed = 0;
        $unresolved = [];

        foreach ($decisions as $additionId => $decision) {
            $addition = $story->additions()->whereKey($additionId)->first();

            if (! $addition) {
                continue;
            }

            if ($decision === 'remove') {
                [$article, $matched] = $this->removeClaim((string) $story->article_text, $addition->claim);

                if (! $matched) {
                    $unresolved[] = $addition->claim;

                    continue;
                }

                $previous = (string) $story->article_text;
                $story->update(['article_text' => $article]);

                StoryEdit::create([
                    'story_id' => $story->id,
                    'field' => 'article_text',
                    'previous_value' => $previous,
                    'new_value' => $article,
                    'ai_command' => 'removed sourced claim: '.$addition->source,
                ]);

                $addition->update([
                    'status' => StoryAddition::STATUS_DECLINED,
                    'resolved_by' => $user?->id,
                    'resolved_at' => now(),
                ]);

                $removed++;

                continue;
            }

            $addition->update([
                'status' => StoryAddition::STATUS_APPROVED,
                'resolved_by' => $user?->id,
                'resolved_at' => now(),
            ]);

            $kept++;
        }

        return compact('kept', 'removed', 'unresolved');
    }

    public function pendingCount(Story $story): int
    {
        return $story->additions()->pending()->count();
    }

    /**
     * @return array{0: string, 1: bool}
     */
    public function removeClaim(string $html, string $claim): array
    {
        $pattern = $this->claimPattern($claim);

        if ($pattern === null) {
            return [$html, false];
        }

        $matched = false;
        $updated = preg_replace_callback($pattern, function () use (&$matched) {
            $matched = true;

            return '';
        }, $html);

        if (! $matched || $updated === null) {
            return [$html, false];
        }

        return [$this->tidy($updated), true];
    }

    /**
     * Match the claim sentence by sentence-fragment so it still lines up once
     * Markdown has become HTML and the CMS editor has reshaped the markup.
     */
    private function claimPattern(string $claim): ?string
    {
        $words = preg_split('/\s+/u', trim($claim), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return null;
        }

        $gap = '(?:<[^>]*>|&(?:amp|nbsp|quot|apos|#39|rsquo|lsquo|ldquo|rdquo);|[\s\x{00A0}])+';
        $parts = array_map(fn (string $word) => $this->wordPattern($word), $words);

        return '/'.implode($gap, $parts).'/iu';
    }

    private function wordPattern(string $word): string
    {
        $pattern = '';

        foreach (mb_str_split(mb_strtolower($word)) as $character) {
            $pattern .= match ($character) {
                "'", '`' => "(?:['’‘`]|&rsquo;|&lsquo;|&apos;|&#0*39;)",
                '"' => '(?:["“”]|&quot;|&#0*34;)',
                '-' => '(?:[-–—]|&ndash;|&mdash;)',
                default => preg_quote($character, '/'),
            };
        }

        return $pattern;
    }

    private function tidy(string $html): string
    {
        $html = preg_replace('/<(p|h2|h3|li|blockquote)[^>]*>(?:\s|&nbsp;|&#\d+;)*<\/\1>/i', '', $html) ?? $html;
        $html = preg_replace('/(?:\s|&nbsp;){2,}/', ' ', $html) ?? $html;
        $html = preg_replace('/\s+(<\/(?:p|h2|h3|strong|em)>)/i', '$1', $html) ?? $html;

        return trim($html);
    }
}
