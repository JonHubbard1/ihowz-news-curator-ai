<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessStoryWithAi;
use App\Models\Story;
use App\Services\DiscoveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StoryCreationController extends Controller
{
    private const MAX_REFERENCES = 3;

    public function index(Request $request)
    {
        return view('create.index', [
            'maxReferences' => self::MAX_REFERENCES,
            'presetHeadline' => (string) $request->query('headline', ''),
            'presetNotes' => (string) $request->query('notes', ''),
            'presetReferences' => (string) $request->query('reference_urls', ''),
        ]);
    }

    public function storeUrl(Request $request, DiscoveryService $discovery)
    {
        $data = $request->validate([
            'url' => 'required|url|max:2048',
            'headline' => 'nullable|string|max:500',
        ]);

        $candidate = $discovery->fromUrl($data['url']);

        if (Story::where('url', $candidate['url'])->orWhere('url', $data['url'])->exists()) {
            return back()->with('error', 'That article is already in the system. Look for it on the Triage or Editorial feed.')->withInput();
        }

        $story = Story::create([
            'url' => $candidate['url'],
            'headline' => Str::limit(trim((string) ($data['headline'] ?? '')) ?: $candidate['headline'], 500),
            'source' => $candidate['source'],
            'snippet' => $candidate['snippet'],
            'status' => Story::STATUS_USED,
            'origin' => Story::ORIGIN_URL,
        ]);

        ProcessStoryWithAi::dispatch($story->id);

        $message = 'Story added — the AI factory is writing it now.';
        if (! $candidate['readable']) {
            $message = 'Story added, but that page would not open, so the draft will be written from the headline. Check it closely before publishing.';
        }

        return redirect()->route('editorial')->with('success', $message);
    }

    public function storeNotes(Request $request)
    {
        $data = $request->validate([
            'headline' => 'required|string|max:500',
            'notes' => 'required|string|min:20|max:8000',
            'reference_urls' => 'nullable|string|max:2000',
        ]);

        $references = $this->referenceUrls((string) ($data['reference_urls'] ?? ''));

        if ($references === null) {
            return back()->with('error', 'One of your reference links is not a complete URL — include https://').withInput();
        }

        $story = Story::create([
            'url' => null,
            'headline' => $data['headline'],
            'source' => 'Curator notes',
            'notes' => $data['notes'],
            'raw_metadata' => ['reference_urls' => $references],
            'status' => Story::STATUS_USED,
            'origin' => Story::ORIGIN_NOTES,
        ]);

        ProcessStoryWithAi::dispatch($story->id);

        return redirect()->route('editorial')->with('success', 'Your notes are with the AI factory. Watch the In Progress list for the draft.');
    }

    /**
     * One reference link per line (or comma separated), newest list capped.
     *
     * @return array<int, string>|null null when a line is not a usable URL
     */
    private function referenceUrls(string $field): ?array
    {
        $urls = [];

        foreach (preg_split('/[\r\n,]+/', $field) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (! filter_var($line, FILTER_VALIDATE_URL)) {
                return null;
            }

            $urls[] = $line;
        }

        return array_slice($urls, 0, self::MAX_REFERENCES);
    }
}
