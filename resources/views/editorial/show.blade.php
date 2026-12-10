@extends('layouts.app')

@section('title', 'Review Draft')

@section('content')
    @php $pendingAdditions = $story->additions->filter(fn ($addition) => $addition->isPending()); @endphp
    <div x-data="imageGenerator({{ $story->id }}, {{ json_encode(session('previousImageUrl', $story->image_url)) }})" x-init="startPolling()" :class="{ 'pointer-events-none': showOverlay }">
        <div class="mb-4">
            <a href="{{ route('editorial') }}" class="text-sm font-medium text-gray-500 hover:text-gray-900">← Back to Editorial</a>
        </div>

        @if (session('success'))
            <div class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
        @endif

        <div x-show="showOverlay" x-transition.opacity class="fixed inset-0 z-50 flex items-center justify-center bg-black/60" x-cloak>
            <div class="max-w-xs rounded-2xl bg-white px-8 py-6 text-center shadow-2xl">
                <div x-show="!errorMessage" class="mx-auto mb-4 h-10 w-10 animate-spin rounded-full border-4 border-teal-200 border-t-teal-700"></div>
                <p class="text-lg font-semibold text-gray-900" x-text="errorMessage || 'Generating Image'"></p>
                <p x-show="!errorMessage" class="mt-1 text-sm text-gray-500">This may take 10–120 seconds.</p>
                <button x-show="errorMessage" type="button" @click="showOverlay = false" class="mt-4 w-full rounded-lg bg-gray-900 px-4 py-2 text-sm font-semibold text-white">Close</button>
            </div>
        </div>

        <template x-if="imageUrl">
            <img :src="imageUrl" alt="" class="mb-4 w-full rounded-xl object-cover">
        </template>

        <form method="POST" action="{{ route('editorial.update', $story) }}" class="space-y-4">
            @csrf
            @method('PUT')

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Headline</label>
                <input name="headline" value="{{ old('headline', $story->headline) }}" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Article</label>
                <input id="article-text" type="hidden" name="article_text" value="{{ old('article_text', $story->article_text) }}">
                <trix-editor input="article-text" class="trix-content min-h-[16rem] w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-base focus:border-teal-500 focus:outline-none"></trix-editor>
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Meta Description</label>
                <input name="meta_description" value="{{ old('meta_description', $story->meta_description) }}" maxlength="320" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700">Category</label>
                    <input name="suggested_category" value="{{ old('suggested_category', $story->suggested_category) }}" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                </div>
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700">Tags (comma separated)</label>
                    <input name="suggested_tags" value="{{ old('suggested_tags', implode(', ', $story->suggested_tags ?? [])) }}" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                </div>
            </div>

            <div class="flex gap-3">
                <button type="submit" class="flex-1 rounded-lg bg-gray-900 px-4 py-3 text-sm font-semibold text-white active:bg-gray-800">Save changes</button>
            </div>
        </form>

        <!-- Length Presets -->
        <div class="mt-4">
            <p class="mb-2 text-sm font-medium text-gray-700">Article length</p>
            <div class="flex gap-3">
                <form method="POST" action="{{ route('editorial.set-length', $story) }}" class="flex-1">
                    @csrf
                    <input type="hidden" name="length" value="short">
                    <button type="submit" class="w-full rounded-lg border px-3 py-2 text-sm font-semibold {{ $currentLength === 'short' ? 'border-2 border-teal-600 bg-teal-50 text-teal-800 shadow-sm' : 'border-gray-300 bg-white text-gray-700 active:bg-gray-100' }}">Short</button>
                </form>
                <form method="POST" action="{{ route('editorial.set-length', $story) }}" class="flex-1">
                    @csrf
                    <input type="hidden" name="length" value="medium">
                    <button type="submit" class="w-full rounded-lg border px-3 py-2 text-sm font-semibold {{ $currentLength === 'medium' ? 'border-2 border-teal-600 bg-teal-50 text-teal-800 shadow-sm' : 'border-gray-300 bg-white text-gray-700 active:bg-gray-100' }}">Medium</button>
                </form>
                <form method="POST" action="{{ route('editorial.set-length', $story) }}" class="flex-1">
                    @csrf
                    <input type="hidden" name="length" value="long">
                    <button type="submit" class="w-full rounded-lg border px-3 py-2 text-sm font-semibold {{ $currentLength === 'long' ? 'border-2 border-teal-600 bg-teal-50 text-teal-800 shadow-sm' : 'border-gray-300 bg-white text-gray-700 active:bg-gray-100' }}">Long</button>
                </form>
            </div>
        </div>

        <!-- AI Command Bar -->
        <form method="POST" action="{{ route('editorial.ai-command', $story) }}" class="mt-4">
            @csrf
            <label class="mb-1 block text-sm font-medium text-gray-700">AI Command</label>
            <div class="flex gap-2">
                <input name="command" placeholder="e.g. Make the tone more professional" class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none">
                <button type="submit" class="rounded-lg bg-purple-600 px-4 py-2 text-sm font-semibold text-white active:bg-purple-700">Run</button>
            </div>
        </form>

        @if ($story->notes)
            <details class="mt-4 rounded-xl border border-gray-200 bg-gray-50 p-3">
                <summary class="text-sm font-semibold text-gray-700">The notes this was written from</summary>
                <p class="mt-2 whitespace-pre-line text-xs leading-relaxed text-gray-600">{{ $story->notes }}</p>
                @if ($story->referenceUrls() !== [])
                    <ul class="mt-2 space-y-1">
                        @foreach ($story->referenceUrls() as $reference)
                            <li>
                                <a href="{{ $reference }}" target="_blank" rel="noopener" class="break-all text-xs font-medium text-teal-700 hover:underline">{{ $reference }}</a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </details>
        @endif

        @if ($story->additions->isNotEmpty())
            <section class="mt-4 rounded-xl border p-4 {{ $pendingAdditions->isNotEmpty() ? 'border-amber-300 bg-amber-50' : 'border-gray-200 bg-white' }}">
                <h3 class="text-sm font-semibold uppercase tracking-wide {{ $pendingAdditions->isNotEmpty() ? 'text-amber-800' : 'text-gray-500' }}">
                    Statements from outside your notes
                </h3>
                <p class="mt-1 text-xs leading-relaxed text-gray-600">
                    The assistant added {{ $story->additions->count() }} {{ Str::plural('statement', $story->additions->count()) }} that {{ $story->additions->count() === 1 ? 'was not' : 'were not' }} in your notes. Check each source, then keep or remove it. Publishing stays blocked until every one is decided.
                </p>

                <form method="POST" action="{{ route('editorial.additions', $story) }}" class="mt-3 space-y-3">
                    @csrf

                    @foreach ($story->additions as $addition)
                        <div class="rounded-lg border border-gray-200 bg-white p-3">
                            <p class="text-sm leading-relaxed text-gray-900">“{{ $addition->claim }}”</p>
                            <p class="mt-1 text-xs font-semibold text-gray-700">Source: {{ $addition->source }}</p>
                            <p class="mt-0.5 text-xs text-gray-500">
                                {{ $addition->kind === \App\Models\StoryAddition::KIND_REFERENCE ? 'Taken from a reference link you supplied' : 'Added from the assistant’s general PRS knowledge' }}
                            </p>
                            @if ($addition->url)
                                <a href="{{ $addition->url }}" target="_blank" rel="noopener" class="mt-1 inline-block break-all text-xs font-medium text-teal-700 hover:underline">{{ $addition->url }}</a>
                            @endif

                            @if ($addition->isPending())
                                <div class="mt-2 flex gap-2">
                                    <label class="flex-1">
                                        <input type="radio" name="decisions[{{ $addition->id }}]" value="keep" class="peer sr-only" required>
                                        <span class="block cursor-pointer rounded-lg border border-gray-300 bg-white px-3 py-2 text-center text-xs font-semibold text-gray-700 peer-checked:border-green-600 peer-checked:bg-green-600 peer-checked:text-white">Keep it</span>
                                    </label>
                                    <label class="flex-1">
                                        <input type="radio" name="decisions[{{ $addition->id }}]" value="remove" class="peer sr-only" required>
                                        <span class="block cursor-pointer rounded-lg border border-gray-300 bg-white px-3 py-2 text-center text-xs font-semibold text-gray-700 peer-checked:border-red-600 peer-checked:bg-red-600 peer-checked:text-white">Remove it</span>
                                    </label>
                                </div>
                            @else
                                <p class="mt-2 text-xs font-semibold {{ $addition->status === \App\Models\StoryAddition::STATUS_APPROVED ? 'text-green-700' : 'text-red-700' }}">
                                    {{ $addition->status === \App\Models\StoryAddition::STATUS_APPROVED ? 'Kept — you approved this source' : 'Removed from the article' }}
                                    · {{ $addition->resolvedBy?->name ?? 'Unknown' }} · {{ $addition->resolved_at?->diffForHumans() }}
                                </p>
                            @endif
                        </div>
                    @endforeach

                    @if ($pendingAdditions->isNotEmpty())
                        <button type="submit" class="w-full rounded-lg bg-gray-900 px-4 py-3 text-sm font-semibold text-white active:bg-gray-800">
                            Save my decisions
                        </button>
                        <p class="text-xs leading-relaxed text-gray-500">Removing a statement deletes that sentence from the article. If you had already reworded it, the sentence will not be found — delete it in the editor, then save this again.</p>
                    @endif
                </form>
            </section>
        @endif

        <form method="POST" action="{{ route('editorial.regenerate-image', $story) }}" class="mt-4" @submit.prevent="submitRegenerate">
            @csrf
            <button type="submit" class="w-full rounded-lg border border-gray-300 bg-white px-4 py-3 text-sm font-semibold text-gray-700 active:bg-gray-100">
                Regenerate image
            </button>
        </form>

        <form method="POST" action="{{ route('editorial.publish', $story) }}" class="mt-6">
            @csrf
            @if ($pendingAdditions->isNotEmpty())
                <p class="mb-2 rounded-lg bg-amber-100 p-3 text-xs font-semibold text-amber-900">
                    Publishing is locked while {{ $pendingAdditions->count() }} {{ Str::plural('statement', $pendingAdditions->count()) }} from outside your notes are undecided. Keep or remove them above.
                </p>
                <button type="button" disabled
                    class="w-full cursor-not-allowed rounded-lg bg-gray-300 px-4 py-4 text-base font-bold text-gray-500">
                    Publish to iHowz
                </button>
            @else
                <button type="submit" class="w-full rounded-lg bg-green-600 px-4 py-4 text-base font-bold text-white shadow-lg active:bg-green-700">
                    Publish to iHowz
                </button>
            @endif
        </form>

        <script>
            function imageGenerator(storyId, initialImageUrl) {
                return {
                    imageUrl: initialImageUrl || null,
                    showOverlay: {{ request('generating') ? 'true' : 'false' }},
                    errorMessage: null,
                    attempts: 0,
                    checkUrl: '/editorial/' + storyId + '/image-status',

                    startPolling() {
                        if (!this.showOverlay) return;
                        this.poll();
                    },

                    poll() {
                        this.attempts++;

                        // Give up after ~5 minutes of polling and show an error.
                        if (this.attempts > 100) {
                            this.errorMessage = 'Image generation is taking too long. Please refresh the page later.';
                            return;
                        }

                        fetch(this.checkUrl)
                            .then(r => r.json())
                            .then(data => {
                                if (data.image_url && data.image_url !== this.imageUrl) {
                                    this.imageUrl = data.image_url;
                                    this.showOverlay = false;
                                    this.errorMessage = null;
                                } else {
                                    setTimeout(() => this.poll(), 3000);
                                }
                            })
                            .catch(() => setTimeout(() => this.poll(), 5000));
                    },

                    submitRegenerate(event) {
                        this.showOverlay = true;
                        this.errorMessage = null;
                        this.attempts = 0;
                        this.poll();
                        event.target.submit();
                    }
                }
            }
        </script>
    </div>
@endsection
