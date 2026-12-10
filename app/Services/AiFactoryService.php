<?php

namespace App\Services;

use App\Models\AiSetting;
use App\Models\Story;
use App\Models\StoryAddition;
use App\Models\StoryEdit;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenAI;
use OpenAI\Exceptions\ErrorException;

class AiFactoryService
{
    public function __construct(private AiCostLogger $costLogger) {}

    private function client(int $timeout = 60): OpenAI\Client
    {
        $settings = AiSetting::current();
        if (! $settings->openai_api_key) {
            throw new \RuntimeException('OpenAI API key is not configured.');
        }

        return OpenAI::factory()
            ->withApiKey($settings->openai_api_key)
            ->withHttpClient(new Client(['timeout' => $timeout]))
            ->make();
    }

    private function llmModel(): string
    {
        return AiSetting::current()->llm_model ?: config('news.default_llm_model');
    }

    /**
     * Raw chat completion returned as an array, for callers that supply their
     * own model, prompt and parsing (discovery filter, preference digest).
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @return array<string, mixed>
     */
    public function chatArray(string $model, array $messages, float $temperature = 0.6, ?int $timeout = null, ?int $maxTokens = null): array
    {
        $payload = [
            'model' => $model,
            'temperature' => $temperature,
            'messages' => $messages,
        ];

        if ($maxTokens !== null) {
            $payload['max_tokens'] = $maxTokens;
        }

        return $this->client($timeout ?? 60)->chat()->create($payload)->toArray();
    }

    private function imageModel(): string
    {
        return AiSetting::current()->image_model ?: config('news.default_image_model');
    }

    private function imageProvider(): string
    {
        return AiSetting::current()->image_provider ?: 'openai';
    }

    private function falApiKey(): ?string
    {
        return AiSetting::current()->fal_api_key;
    }

    private function falModel(): string
    {
        return AiSetting::current()->fal_model ?: 'fal-ai/flux-pro/v1.1-ultra';
    }

    private function brandVoice(): string
    {
        return AiSetting::current()->brand_voice ?: config('news.brand_voice');
    }

    private function imageCostUsd(): float
    {
        $settings = AiSetting::current();

        return (float) $settings->image_cost_per_image * ((float) $settings->cost_markup_multiplier ?: 1.0);
    }

    private function falCostUsd(): float
    {
        $settings = AiSetting::current();

        return (float) $settings->fal_cost_per_image * ((float) $settings->cost_markup_multiplier ?: 1.0);
    }

    public function process(Story $story): void
    {
        $story->update(['status' => Story::STATUS_PROCESSING]);

        try {
            $rawText = $this->researchUrl($story->url);
            [$headline, $article, $category, $tags, $meta] = $this->synthesizeArticle($story, $rawText);

            // Image generation is best-effort. If the API key lacks image access,
            // we still produce a draft so the editorial workflow is not blocked.
            $imageUrl = null;
            try {
                $imagePrompt = $this->generateImagePrompt($story, $headline, $article);
                $imageUrl = $this->generateImage($story, $imagePrompt);
            } catch (\Throwable $imageException) {
                report($imageException);
            }

            $story->update([
                'headline' => $headline,
                'article_text' => $article,
                'suggested_category' => $category,
                'suggested_tags' => $tags,
                'meta_description' => $meta,
                'image_url' => $imageUrl,
                'status' => Story::STATUS_DRAFT,
            ]);

            StoryEdit::create([
                'story_id' => $story->id,
                'field' => 'article_text',
                'previous_value' => '',
                'new_value' => $article,
                'ai_command' => 'length:medium (initial)',
            ]);
        } catch (\Throwable $e) {
            $story->update(['status' => Story::STATUS_USED]);
            throw $e;
        }
    }

    /**
     * Turn a curator's own notes into a draft. Unlike the discovery path this
     * records every statement the model introduced beyond those notes, because
     * those have to be approved or removed before the story can publish.
     */
    public function processFromNotes(Story $story): void
    {
        $story->update(['status' => Story::STATUS_PROCESSING]);

        try {
            $references = $this->gatherReferences($story);
            [$headline, $article, $category, $tags, $meta, $additions] = $this->synthesizeFromNotes($story, $references);

            $imageUrl = null;
            try {
                $imagePrompt = $this->generateImagePrompt($story, $headline, $article);
                $imageUrl = $this->generateImage($story, $imagePrompt);
            } catch (\Throwable $imageException) {
                report($imageException);
            }

            $story->update([
                'headline' => $headline,
                'article_text' => $article,
                'suggested_category' => $category,
                'suggested_tags' => $tags,
                'meta_description' => $meta,
                'image_url' => $imageUrl,
                'status' => Story::STATUS_DRAFT,
            ]);

            $this->recordAdditions($story, $additions);

            StoryEdit::create([
                'story_id' => $story->id,
                'field' => 'article_text',
                'previous_value' => '',
                'new_value' => $article,
                'ai_command' => 'notes:article (length:medium)',
            ]);
        } catch (\Throwable $e) {
            $story->update(['status' => Story::STATUS_USED]);
            throw $e;
        }
    }

    /**
     * Scrape the reference pages the curator supplied so the model is writing
     * from real copy rather than recall alone.
     */
    private function gatherReferences(Story $story): string
    {
        $blocks = [];

        foreach (array_slice($story->referenceUrls(), 0, 3) as $referenceUrl) {
            $text = $this->researchUrl($referenceUrl);
            if (trim($text) === '') {
                continue;
            }

            $blocks[] = "Reference page: {$referenceUrl}\n".substr($text, 0, 4000);
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: array<int, string>, 4: string, 5: array<int, array<string, mixed>>}
     */
    private function synthesizeFromNotes(Story $story, string $references): array
    {
        $client = $this->client();
        $settings = AiSetting::current();
        $targetLength = (int) $settings->article_length_medium;
        $brandName = config('news.brand_name');

        $referenceBlock = $references !== ''
            ? "REFERENCE PAGES (you may use these as sources):\n{$references}"
            : 'No reference pages were supplied, so any fact beyond the notes comes from your own knowledge and must be labelled "General PRS background".';

        $prompt = 'You are the senior editor for '.$brandName.", a trusted voice in the UK Private Rental Sector.

A curator has handed you their own notes. Turn them into a publish-ready news article for landlords and letting agents.

CURATOR'S NOTES:
{$story->notes}

{$referenceBlock}

RULES:
- Build the article on the curator's notes and use every point in them that is relevant.
- You may add general context: explain how the law or process works and what the development means for landlords and agents.
- Any specific fact you add that is NOT in the notes - figures, dates, statistics, named people or organisations, legislation, court rulings, prices - must also be listed in the \"external_facts\" array with the source it came from.
- For each external fact give a \"source\" naming the publication, dataset or body (for example \"ONS private rental market data, June 2026\" or \"Renters (Reform) Bill 2025\"). Use \"General PRS background\" when the point comes from your general knowledge with no identifiable publication.
- Set \"kind\" to \"reference\" when the fact came from one of the reference pages above, otherwise \"background\".
- Copy each \"claim\" word for word from the sentence as it appears in your article.
- Never invent quotes. Never state a figure you cannot attribute - if you cannot name a source, leave it out.
- Tone: {$this->brandVoice()}. Target length: approximately {$targetLength} words.
- Structure: compelling headline, 1-paragraph intro, 3-5 concise body paragraphs, 1-paragraph practical takeaway.
- Suggest a WordPress category (max 30 chars) and 3-5 tags.
- Write a meta description (max 160 chars) that encourages clicks.
- The 'headline' field must contain ONLY the headline text. The 'article' field must contain ONLY the article body. Use Markdown for structure: headings (##), bold, and paragraphs. Do NOT put the headline inside the article body, and do NOT mark external facts inside the body - list them only in external_facts.

Return ONLY valid JSON in this exact format:
{
  \"headline\": \"...\",
  \"article\": \"...\",
  \"category\": \"...\",
  \"tags\": [\"...\"],
  \"meta_description\": \"...\",
  \"external_facts\": [
    {\"claim\": \"...\", \"source\": \"...\", \"url\": \"...\", \"kind\": \"reference|background\"}
  ]
}";

        $model = $this->llmModel();
        $response = $client->chat()->create([
            'model' => $model,
            'temperature' => 0.7,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a careful UK property-industry content editor. Output only valid JSON. Never publish an unsourced claim.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ]);

        $this->costLogger->logLlm($story, $model, $response->toArray());

        $content = trim($response->choices[0]->message->content);
        $content = preg_replace('/^```json\s*|\s*```$/m', '', $content);
        $data = json_decode($content, true) ?: [];

        $articleBody = $data['article'] ?? '';
        if ($articleBody !== '') {
            $articleBody = str($articleBody)->markdown()->toString();
        }

        return [
            $data['headline'] ?? $story->headline,
            $articleBody,
            $data['category'] ?? 'News',
            $data['tags'] ?? [],
            $data['meta_description'] ?? '',
            $data['external_facts'] ?? [],
        ];
    }

    /**
     * @param  array<int, mixed>  $additions
     */
    private function recordAdditions(Story $story, array $additions): void
    {
        foreach ($additions as $addition) {
            if (! is_array($addition)) {
                continue;
            }

            $claim = $this->normaliseClaim((string) ($addition['claim'] ?? ''));
            if ($claim === '') {
                continue;
            }

            StoryAddition::create([
                'story_id' => $story->id,
                'claim' => $claim,
                'source' => Str::limit(trim((string) ($addition['source'] ?? '')) ?: 'General PRS background', 255),
                'url' => isset($addition['url']) && filter_var($addition['url'], FILTER_VALIDATE_URL) ? $addition['url'] : null,
                'kind' => ($addition['kind'] ?? null) === StoryAddition::KIND_REFERENCE ? StoryAddition::KIND_REFERENCE : StoryAddition::KIND_BACKGROUND,
                'status' => StoryAddition::STATUS_PENDING,
            ]);
        }
    }

    /**
     * Strip Markdown the model may have echoed into the claim so it can still be
     * found inside the converted HTML article.
     */
    private function normaliseClaim(string $claim): string
    {
        $claim = preg_replace('/\[(.*?)\]\((.*?)\)/', '$1', $claim) ?? $claim;
        $claim = str_replace(['**', '__'], '', $claim);
        $claim = trim($claim, " \t\n\0\x0B*-");

        return trim(preg_replace('/\s+/u', ' ', $claim) ?? $claim);
    }

    public function applyCommand(Story $story, string $command): string
    {
        $client = $this->client();
        $model = $this->llmModel();
        $response = $client->chat()->create([
            'model' => $model,
            'temperature' => 0.6,
            'messages' => [
                ['role' => 'system', 'content' => 'You are an expert UK property-industry editor.'],
                ['role' => 'user', 'content' => 'Given this article for '.config('news.brand_name').":\n\n{$story->article_text}\n\nInstruction: {$command}\n\nReturn the revised full article text only, preserving the same tone and brand voice ({$this->brandVoice()})."],
            ],
        ]);

        $this->costLogger->logEdit($story, $model, $response->toArray());

        $revised = trim($response->choices[0]->message->content);

        StoryEdit::create([
            'story_id' => $story->id,
            'field' => 'article_text',
            'previous_value' => $story->article_text,
            'new_value' => $revised,
            'ai_command' => $command,
        ]);

        $story->update(['article_text' => $revised]);

        return $revised;
    }

    public function regenerateImage(Story $story): string
    {
        $prompt = $this->generateImagePrompt($story, $story->headline, $story->article_text ?? '');
        $url = $this->generateImage($story, $prompt);
        $story->update(['image_url' => $url]);

        return $url;
    }

    public function resizeArticle(Story $story, string $length): string
    {
        $settings = AiSetting::current();

        $wordCount = match ($length) {
            'short' => (int) $settings->article_length_short,
            'long' => (int) $settings->article_length_long,
            default => (int) $settings->article_length_medium,
        };

        $client = $this->client();
        $model = $this->llmModel();

        $command = "Rewrite this article to be approximately {$wordCount} words. Keep the same topic, facts, and tone. Trim or expand detail as needed to hit the target length while preserving the key information for landlords.";

        $response = $client->chat()->create([
            'model' => $model,
            'temperature' => 0.6,
            'messages' => [
                ['role' => 'system', 'content' => 'You are an expert UK property-industry editor. Output the revised article as Markdown. Use ## for sub-headings, **bold** for emphasis, and blank lines between paragraphs. Do NOT include the headline inside the article body.'],
                ['role' => 'user', 'content' => 'Given this article for '.config('news.brand_name').":\n\n{$story->article_text}\n\nInstruction: {$command}\n\nReturn the revised full article text only, preserving the same tone and brand voice ({$this->brandVoice()})."],
            ],
        ]);

        $this->costLogger->logEdit($story, $model, $response->toArray());

        $revised = $this->extractArticleBody($response->choices[0]->message->content);

        StoryEdit::create([
            'story_id' => $story->id,
            'field' => 'article_text',
            'previous_value' => $story->article_text,
            'new_value' => $revised,
            'ai_command' => "length:{$length} ({$wordCount} words)",
        ]);

        $story->update(['article_text' => $revised]);

        return $revised;
    }

    private function researchUrl(string $url): string
    {
        // Follow redirects to reach the real article, bypassing Google consent pages.
        $response = Http::withOptions(['verify' => false, 'allow_redirects' => true])
            ->timeout(15)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; iHowzBot/1.0)'])
            ->get($url);

        $finalUrl = $response->effectiveUri();
        if ($finalUrl && str_contains((string) $finalUrl, 'consent.google.com')) {
            return '';
        }

        $text = $this->extractArticleText($response->body());

        // If extracted text looks like a consent/cookie wall, return empty.
        if (str_contains(strtolower($text), 'before you continue') ||
            str_contains(strtolower($text), 'accept all cookies') ||
            str_contains(strtolower($text), 'reject all cookies') ||
            str_contains(strtolower($text), 'google uses cookies') ||
            str_contains(strtolower($text), 'this site uses cookies')
        ) {
            return '';
        }

        return $text;
    }

    private function extractArticleBody(string $text): string
    {
        $text = trim($text);

        // Convert any Markdown the LLM returned into clean HTML paragraphs.
        $html = str($text)
            ->markdown()
            ->toString();

        // Tidy up: strip outer wrapper tags if the whole thing is wrapped.
        $html = preg_replace('/^<p>(.*)<\/p>$/s', '$1', trim($html));

        return $html;
    }

    private function extractArticleText(string $html): string
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);
        foreach (['script', 'style', 'nav', 'footer', 'header', 'aside'] as $tag) {
            foreach ($xpath->query("//{$tag}") as $node) {
                $node->parentNode->removeChild($node);
            }
        }

        $paragraphs = $dom->getElementsByTagName('p');
        $texts = [];
        foreach ($paragraphs as $p) {
            $t = trim($p->textContent);
            if (strlen($t) > 40) {
                $texts[] = $t;
            }
        }

        return substr(implode("\n\n", $texts), 0, 8000);
    }

    private function synthesizeArticle(Story $story, string $rawText): array
    {
        $client = $this->client();

        // When scraping fails, fall back to headline + snippet so the LLM can still
        // write about the actual news topic instead of generic cookie boilerplate.
        $sourceContext = trim($rawText) !== ''
            ? substr($rawText, 0, 6000)
            : "Source headline: {$story->headline}\nSource snippet: ".($story->snippet ?: 'No snippet available.');

        $settings = AiSetting::current();
        $targetLength = (int) $settings->article_length_medium;

        $prompt = 'You are the senior editor for '.config('news.brand_name').", a trusted voice in the UK Private Rental Sector.

Your task: write a unique, original, SEO-friendly news article for landlords and letting agents.

CRITICAL RULES:
- The source headline is: '{$story->headline}'. Your article MUST be about this exact topic.
- Do NOT write about generic cookie notices, privacy pop-ups, consent banners, or data protection unless that is genuinely the main story.
- If the source text is short or mostly boilerplate, infer the real news from the headline and write about that topic.
- Do NOT copy sentences verbatim from the source.
- Synthesize facts, add context, and explain what it means for landlords.
- Tone: {$this->brandVoice()}.
- Target length: approximately {$targetLength} words.
- Structure: compelling headline, 1-paragraph intro, 3-5 concise body paragraphs, 1-paragraph practical takeaway.
- Suggest a WordPress category (max 30 chars) and 3-5 tags.
- Write a meta description (max 160 chars) that encourages clicks.
- The 'headline' field must contain ONLY the headline text. The 'article' field must contain ONLY the article body. Use Markdown for structure: headings (##), bold, and paragraphs. Do NOT put the headline inside the article body.

Return ONLY valid JSON in this exact format:
{
  \"headline\": \"...\",
  \"article\": \"...\",
  \"category\": \"...\",
  \"tags\": [\"...\"],
  \"meta_description\": \"...\"
}

Source URL: {$story->url}
Source content:
{$sourceContext}";

        $model = $this->llmModel();
        $response = $client->chat()->create([
            'model' => $model,
            'temperature' => 0.7,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful UK property-industry content editor. Output only valid JSON.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ]);

        $this->costLogger->logLlm($story, $model, $response->toArray());

        $content = trim($response->choices[0]->message->content);
        $content = preg_replace('/^```json\s*|\s*```$/m', '', $content);
        $data = json_decode($content, true);

        $articleBody = $data['article'] ?? '';
        if ($articleBody !== '') {
            $articleBody = str($articleBody)->markdown()->toString();
        }

        return [
            $data['headline'] ?? $story->headline,
            $articleBody,
            $data['category'] ?? 'News',
            $data['tags'] ?? [],
            $data['meta_description'] ?? '',
        ];
    }

    private function generateImagePrompt(Story $story, string $headline, string $article): string
    {
        $client = $this->client();
        $model = $this->llmModel();

        $brandName = config('news.brand_name');
        $articleExcerpt = substr($article, 0, 900);

        $response = $client->chat()->create([
            'model' => $model,
            'temperature' => 0.7,
            'messages' => [
                ['role' => 'system', 'content' => 'You are an expert prompt engineer for AI image generators used by a UK property news website. You write detailed, literal prompts for photorealistic editorial photography.'],
                ['role' => 'user', 'content' => "We need a single, high-quality landscape banner image for a news article on {$brandName}.

Headline: '{$headline}'
Article excerpt: {$articleExcerpt}

Write a concise but specific image-generation prompt (60–120 words) that will produce a photorealistic editorial photograph suitable for a UK property-industry news story. The scene should clearly relate to the article topic and feel like stock photography from a reputable news or property website.

Requirements:
- Realistic photography style, natural lighting, no illustrations, no cartoons, no AI-looking artefacts.
- Subject must be centred horizontally and vertically so it survives a centre-crop to 1280x512 pixels.
- Prefer wide, landscape-friendly scenes: exteriors of houses/flats, streets, letting-agent office interiors, hands signing documents, keys on a table, etc.
- Avoid busy crowds, small text, or fine detail that will be lost in a banner crop.
- No text, logos, watermarks, captions, or words in the image.
- Use simple, literal language that the image model will follow accurately.

Return only the prompt text."],
            ],
        ]);

        $this->costLogger->logLlm($story, $model, $response->toArray());

        return trim($response->choices[0]->message->content);
    }

    private function generateImage(Story $story, string $prompt): string
    {
        if ($this->imageProvider() === 'fal') {
            return $this->generateFalImage($story, $prompt);
        }

        return $this->generateOpenAiImage($story, $prompt);
    }

    private function generateOpenAiImage(Story $story, string $prompt): string
    {
        $model = $this->imageModel();

        // gpt-image-1 can take 60-120 seconds; DALL-E is usually much faster.
        $client = $this->client($model === 'gpt-image-1' ? 180 : 60);

        try {
            $payload = [
                'model' => $model,
                'prompt' => $prompt,
                'n' => 1,
            ];

            // gpt-image-1 and DALL-E families have different accepted parameters.
            if ($model === 'gpt-image-1') {
                $payload['quality'] = 'medium';
                $payload['size'] = '1536x1024';
            } else {
                $payload['quality'] = 'standard';
                $payload['size'] = '1792x1024';
            }

            $response = $client->images()->create($payload);

            $first = $response->data[0];
            $raw = json_decode(json_encode($first), true);

            $this->costLogger->logImage($story, 'openai', $model, $this->imageCostUsd(), [
                'keys' => array_keys($raw),
            ]);

            if (! empty($first->url)) {
                return $first->url;
            }

            if (isset($raw['b64_json']) && $raw['b64_json'] !== '') {
                return $this->storeBase64Image($story, $raw['b64_json']);
            }

            throw new \RuntimeException('OpenAI image response did not contain a URL or base64 data. Keys: '.implode(', ', array_keys($raw)));
        } catch (ErrorException $e) {
            // Fallback to dall-e-2 if the chosen model is unavailable on this key.
            if (str_contains($e->getMessage(), 'does not exist') && $model !== 'dall-e-2') {
                $response = $client->images()->create([
                    'model' => 'dall-e-2',
                    'prompt' => $prompt,
                    'size' => '1024x512',
                    'n' => 1,
                ]);

                $this->costLogger->logImage($story, 'openai', 'dall-e-2', $this->imageCostUsd());

                return $response->data[0]->url;
            }

            throw $e;
        }
    }

    private function storeBase64Image(Story $story, string $base64): string
    {
        $bytes = base64_decode($base64, true);
        if ($bytes === false) {
            throw new \RuntimeException('Failed to decode base64 image from OpenAI.');
        }

        $filename = 'generated/'.$story->id.'-'.time().'.png';

        if (! Storage::disk('public')->put($filename, $bytes)) {
            throw new \RuntimeException('Failed to save generated image to disk.');
        }

        return asset('storage/'.$filename);
    }

    private function generateFalImage(Story $story, string $prompt): string
    {
        $key = $this->falApiKey();
        if (! $key) {
            throw new \RuntimeException('FAL API key is not configured.');
        }

        $model = $this->falModel();
        $url = "https://queue.fal.run/{$model}";

        // Submit the request to FAL's queue.
        $submit = Http::withHeaders([
            'Authorization' => "Key {$key}",
            'Content-Type' => 'application/json',
        ])->withOptions(['verify' => false])
            ->timeout(30)
            ->post($url, [
                'prompt' => $prompt,
                'image_size' => 'landscape_16_9',
                'aspect_ratio' => '16:9',
                'num_images' => 1,
            ]);

        $submit->throw();
        $data = $submit->json();

        // Fast path: synchronous response already contains the image.
        $imageUrl = $this->extractFalImageUrl($data);
        if ($imageUrl) {
            $this->costLogger->logImage($story, 'fal', $model, $this->falCostUsd(), ['queue' => false]);

            return $imageUrl;
        }

        // Async path: poll the status_url until the request is completed, then fetch response_url.
        $statusUrl = $data['status_url'] ?? null;
        $responseUrl = $data['response_url'] ?? null;
        if (! $statusUrl || ! $responseUrl) {
            throw new \RuntimeException('FAL response did not contain status_url/response_url: '.json_encode($data));
        }

        $start = time();
        $maxWait = 120;
        $pollInterval = 2;

        while (time() - $start < $maxWait) {
            sleep($pollInterval);

            $status = Http::withHeaders([
                'Authorization' => "Key {$key}",
            ])->withOptions(['verify' => false])
                ->timeout(30)
                ->get($statusUrl);

            $status->throw();
            $statusData = $status->json();

            $state = $statusData['status'] ?? 'UNKNOWN';
            if (in_array($state, ['FAILED', 'CANCELLED', 'TIMEOUT'], true)) {
                throw new \RuntimeException("FAL request failed with status: {$state}. Response: ".json_encode($statusData));
            }

            if ($state === 'COMPLETED') {
                $result = Http::withHeaders([
                    'Authorization' => "Key {$key}",
                ])->withOptions(['verify' => false])
                    ->timeout(30)
                    ->get($responseUrl);

                $result->throw();
                $resultData = $result->json();

                $imageUrl = $this->extractFalImageUrl($resultData);
                if ($imageUrl) {
                    $this->costLogger->logImage($story, 'fal', $model, $this->falCostUsd(), ['queue' => true]);

                    return $imageUrl;
                }

                throw new \RuntimeException('FAL response did not contain an image URL: '.json_encode($resultData));
            }
        }

        throw new \RuntimeException('FAL image generation timed out after '.$maxWait.' seconds.');
    }

    private function extractFalImageUrl(array $data): ?string
    {
        if (! empty($data['images'][0]['url'])) {
            return $data['images'][0]['url'];
        }

        if (! empty($data['image']['url'])) {
            return $data['image']['url'];
        }

        if (! empty($data['output']) && is_array($data['output'])) {
            if (! empty($data['output']['images'][0]['url'])) {
                return $data['output']['images'][0]['url'];
            }

            if (! empty($data['output']['image']['url'])) {
                return $data['output']['image']['url'];
            }
        }

        return null;
    }
}
