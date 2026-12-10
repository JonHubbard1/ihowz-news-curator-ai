@extends('layouts.app')

@section('title', 'Create a Story')

@section('content')
    <h2 class="mb-1 text-lg font-bold text-gray-900">Create a Story</h2>
    <p class="mb-4 text-sm text-gray-500">Both options go straight to the AI factory. Nothing is published until you review the draft and tap Publish.</p>

    @if (session('success'))
        <div class="mb-4 rounded-lg bg-green-50 p-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="mb-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ $errors->first() }}</div>
    @endif

    <section class="mb-6 rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
        <h3 class="mb-1 text-sm font-semibold uppercase tracking-wide text-gray-500">From a news URL</h3>
        <p class="mb-3 text-xs text-gray-500">Already know the article you want? Paste its link. We read the page, then rewrite it in the iHowz voice with a new image.</p>

        <form method="POST" action="{{ route('create.url') }}" class="space-y-3">
            @csrf

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Article URL</label>
                <input type="url" name="url" value="{{ old('url') }}" required
                    placeholder="https://www.thenewsroom.co.uk/…"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">
                @error('url')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Working headline <span class="font-normal text-gray-400">(optional)</span></label>
                <input name="headline" value="{{ old('headline') }}" maxlength="500"
                    placeholder="Leave blank to use the page title"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">
                @error('headline')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="w-full rounded-lg bg-teal-700 px-4 py-3 text-sm font-semibold text-white active:bg-teal-800">
                Fetch &amp; write this article
            </button>
        </form>
    </section>

    <section class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm">
        <h3 class="mb-1 text-sm font-semibold uppercase tracking-wide text-gray-500">From your own notes</h3>
        <p class="mb-3 text-xs text-gray-500">Bullet points are fine — your own tip, a briefing you attended, a call from an agent. The assistant builds the article around what you wrote.</p>

        <form method="POST" action="{{ route('create.notes') }}" class="space-y-3">
            @csrf

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Working headline</label>
                <input name="headline" value="{{ old('headline', $presetHeadline ?? '') }}" required maxlength="500"
                    placeholder="e.g. Landlords face new deposit cap from April"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">
                @error('headline')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Your notes</label>
                <textarea name="notes" rows="7" required minlength="20" maxlength="8000"
                    placeholder="- What happened
- Who it affects
- Anything landlords or agents need to do
- Dates, amounts, names you are sure about"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-base focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">{{ old('notes', $presetNotes ?? '') }}</textarea>
                <p class="mt-1 text-xs text-gray-500">At least 20 characters. Anything specific you leave out may be added back as a sourced statement you will need to approve.</p>
                @error('notes')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label class="mb-1 block text-sm font-medium text-gray-700">Reference links <span class="font-normal text-gray-400">(optional, up to {{ $maxReferences }})</span></label>
                <textarea name="reference_urls" rows="3" maxlength="2000" placeholder="One URL per line — GOV.UK guidance, a press release, a report"
                    class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-500/20">{{ old('reference_urls', $presetReferences ?? '') }}</textarea>
                <p class="mt-1 text-xs text-gray-500">The assistant reads these first, so facts it takes from them can be credited to a real page instead of its own recall.</p>
                @error('reference_urls')
                    <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                @enderror
            </div>

            <button type="submit" class="w-full rounded-lg bg-purple-600 px-4 py-3 text-sm font-semibold text-white active:bg-purple-700">
                Write article from my notes
            </button>
        </form>
    </section>
@endsection
