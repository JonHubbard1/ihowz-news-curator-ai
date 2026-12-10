<?php

namespace App\Http\Controllers;

use App\Jobs\PublishToWordPress;
use App\Jobs\RegenerateStoryImage;
use App\Models\Story;
use App\Models\StoryAddition;
use App\Services\AiFactoryService;
use App\Services\SourceConsentService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class EditorialController extends Controller
{
    public function index()
    {
        $working = Story::whereIn('status', [
            Story::STATUS_USED,
            Story::STATUS_PROCESSING,
            Story::STATUS_PUBLISHING,
        ])->latest()->get();

        $drafts = Story::forStatus(Story::STATUS_DRAFT)
            ->withCount(['additions as pending_additions_count' => fn ($query) => $query->where('status', StoryAddition::STATUS_PENDING)])
            ->latest()
            ->get();
        $published = Story::forStatus(Story::STATUS_PUBLISHED)->latest()->get();

        return view('editorial.index', compact('working', 'drafts', 'published'));
    }

    public function show(Story $story)
    {
        $currentLength = $story->edits()
            ->where('ai_command', 'like', 'length:%')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('ai_command');

        $currentLength = $currentLength ? explode(':', $currentLength)[1] : 'medium';
        $currentLength = explode(' ', $currentLength)[0];

        $story->load('additions.resolvedBy');

        return view('editorial.show', compact('story', 'currentLength'));
    }

    /**
     * Record the editor's consent for statements the AI added beyond their notes.
     */
    public function updateAdditions(Request $request, Story $story, SourceConsentService $consent)
    {
        $data = $request->validate([
            'decisions' => 'required|array',
            'decisions.*' => 'required|in:keep,remove',
        ]);

        $result = $consent->resolve($story, $data['decisions'], $request->user());

        if ($result['unresolved'] !== []) {
            return back()->with('error', count($result['unresolved']).' statement could not be removed automatically — delete that sentence from the article, then save the decision again.');
        }

        return back()->with('success', $this->consentMessage($result));
    }

    private function consentMessage(array $result): string
    {
        $parts = [];

        if ($result['kept'] > 0) {
            $parts[] = 'approved '.$result['kept'].' sourced '.Str::plural('statement', $result['kept']);
        }

        if ($result['removed'] > 0) {
            $parts[] = 'removed '.$result['removed'].' sourced '.Str::plural('statement', $result['removed']);
        }

        return $parts === []
            ? 'No decisions were saved.'
            : 'Sourced statements updated: '.implode(' and ', $parts).'.';
    }

    public function update(Request $request, Story $story)
    {
        $data = $request->validate([
            'headline' => 'required|string|max:500',
            'article_text' => 'required|string',
            'meta_description' => 'nullable|string|max:320',
            'suggested_category' => 'nullable|string|max:255',
            'suggested_tags' => 'nullable|string',
        ]);

        $data['suggested_tags'] = array_filter(array_map('trim', explode(',', $data['suggested_tags'] ?? '')));
        $story->update($data);

        return back()->with('success', 'Draft updated.');
    }

    public function aiCommand(Request $request, Story $story, AiFactoryService $ai)
    {
        $command = $request->validate(['command' => 'required|string'])['command'];
        $ai->applyCommand($story, $command);

        return back()->with('success', 'AI edit applied.');
    }

    public function setLength(Request $request, Story $story, AiFactoryService $ai)
    {
        $length = $request->validate(['length' => 'required|in:short,medium,long'])['length'];
        $ai->resizeArticle($story, $length);

        return back()->with('success', 'Article resized to '.$length.'.');
    }

    public function regenerateImage(Story $story)
    {
        RegenerateStoryImage::dispatch($story->id);

        return redirect()
            ->route('editorial.show', ['story' => $story, 'generating' => 1])
            ->with('previousImageUrl', $story->image_url);
    }

    public function imageStatus(Story $story)
    {
        return response()->json([
            'image_url' => $story->image_url,
            'updated_at' => $story->updated_at->toIso8601String(),
        ]);
    }

    public function publish(Story $story, SourceConsentService $consent)
    {
        if ($story->status !== Story::STATUS_DRAFT) {
            return back()->with('error', 'Only drafts can be published.');
        }

        $pending = $consent->pendingCount($story);
        if ($pending > 0) {
            return back()->with('error', 'This draft contains '.$pending.' '.Str::plural('statement', $pending).' from outside your notes. Approve or remove '.($pending === 1 ? 'it' : 'them').' before publishing.');
        }

        $story->update(['status' => Story::STATUS_PUBLISHING]);
        PublishToWordPress::dispatch($story->id, auth()->id());

        return redirect()->route('editorial')->with('success', 'Publishing to WordPress...');
    }
}
