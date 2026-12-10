<?php

namespace Tests\Feature;

use App\Jobs\ProcessStoryWithAi;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ManualStoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_create_screen_requires_authentication(): void
    {
        $this->get(route('create'))->assertRedirect(route('login'));
    }

    public function test_the_create_screen_offers_both_ways_in(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('create'))
            ->assertOk()
            ->assertSee('From a news URL')
            ->assertSee('From your own notes')
            ->assertSee('Nothing is published until you review the draft');
    }

    public function test_a_pasted_url_becomes_a_queued_story_read_from_the_page(): void
    {
        Queue::fake();
        $this->fakeArticlePage();

        $this->actingAs(User::factory()->create())
            ->post(route('create.url'), ['url' => 'https://news.example.test/deposit-cap?utm_source=alert'])
            ->assertRedirect(route('editorial'));

        $story = Story::sole();
        $this->assertSame('Council sets new deposit cap', $story->headline);
        $this->assertSame('news.example.test', $story->source);
        $this->assertSame('https://news.example.test/deposit-cap', $story->url);
        $this->assertSame('Caps take effect in April.', $story->snippet);
        $this->assertSame(Story::STATUS_USED, $story->status);
        $this->assertSame(Story::ORIGIN_URL, $story->origin);
        $this->assertNull($story->trigger_keyword);

        Queue::assertPushed(ProcessStoryWithAi::class, fn (ProcessStoryWithAi $job) => $job->storyId === $story->id);
    }

    public function test_a_working_headline_wins_over_the_page_title(): void
    {
        Queue::fake();
        $this->fakeArticlePage();

        $this->actingAs(User::factory()->create())
            ->post(route('create.url'), [
                'url' => 'https://news.example.test/deposit-cap',
                'headline' => 'Deposit cap confirmed for April',
            ]);

        $this->assertSame('Deposit cap confirmed for April', Story::sole()->headline);
    }

    public function test_an_unreadable_page_still_becomes_a_story_named_from_its_url(): void
    {
        Queue::fake();
        Http::fake(['news.example.test/*' => Http::response('Gateway timeout', 504)]);

        $this->actingAs(User::factory()->create())
            ->post(route('create.url'), ['url' => 'https://news.example.test/renters-rights-bill-timeline']);

        $story = Story::sole();
        $this->assertSame('Renters Rights Bill Timeline', $story->headline);
        $this->assertSame(Story::STATUS_USED, $story->status);
    }

    public function test_a_url_already_in_the_system_is_not_added_again(): void
    {
        Queue::fake();
        $this->fakeArticlePage();
        Story::create([
            'url' => 'https://news.example.test/deposit-cap',
            'headline' => 'Discovered earlier today',
            'status' => Story::STATUS_PENDING,
        ]);

        $this->actingAs(User::factory()->create())
            ->post(route('create.url'), ['url' => 'https://news.example.test/deposit-cap'])
            ->assertSessionHas('error');

        $this->assertCount(1, Story::all());
        $this->assertSame(Story::STATUS_PENDING, Story::sole()->status);
        Queue::assertNotPushed(ProcessStoryWithAi::class);
    }

    public function test_a_malformed_url_is_rejected(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->post(route('create.url'), ['url' => 'news dot example dot test'])
            ->assertSessionHasErrors('url');

        $this->assertDatabaseCount('stories', 0);
    }

    public function test_notes_become_a_story_without_a_source_url(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->post(route('create.notes'), [
                'headline' => 'Agents report a run on HMO licences',
                'notes' => "- Borough is chasing unlicensed HMOs\n- Agents say application queue is 6 weeks\n- Landlords need fire doors done first",
                'reference_urls' => "https://council.example.test/hmo-register\nhttps://blog.example.test/licensing-rundown, https://ons.example.test/hmo-data",
            ])
            ->assertRedirect(route('editorial'));

        $story = Story::sole();
        $this->assertNull($story->url);
        $this->assertSame(Story::ORIGIN_NOTES, $story->origin);
        $this->assertSame(Story::STATUS_USED, $story->status);
        $this->assertStringContainsString('unlicensed HMOs', $story->notes);
        $this->assertSame([
            'https://council.example.test/hmo-register',
            'https://blog.example.test/licensing-rundown',
            'https://ons.example.test/hmo-data',
        ], $story->referenceUrls());

        Queue::assertPushed(ProcessStoryWithAi::class, fn (ProcessStoryWithAi $job) => $job->storyId === $story->id);
    }

    public function test_only_the_first_three_reference_links_are_kept(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())->post(route('create.notes'), [
            'headline' => 'Agents report a run on HMO licences',
            'notes' => '- Borough is chasing unlicensed HMOs across three districts',
            'reference_urls' => "https://one.example.test\nhttps://two.example.test\nhttps://three.example.test\nhttps://four.example.test",
        ]);

        $this->assertCount(3, Story::sole()->referenceUrls());
    }

    public function test_notes_are_required_and_need_some_substance(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('create.notes'), ['headline' => 'Anything'])
            ->assertSessionHasErrors('notes');

        $this->actingAs(User::factory()->create())
            ->post(route('create.notes'), ['headline' => 'Anything', 'notes' => 'too thin'])
            ->assertSessionHasErrors('notes');

        $this->assertDatabaseCount('stories', 0);
    }

    public function test_a_reference_link_must_be_a_complete_url(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())
            ->post(route('create.notes'), [
                'headline' => 'Agents report a run on HMO licences',
                'notes' => '- Borough is chasing unlicensed HMOs across three districts',
                'reference_urls' => 'the council website',
            ])
            ->assertSessionHas('error');

        $this->assertDatabaseCount('stories', 0);
        Queue::assertNotPushed(ProcessStoryWithAi::class);
    }

    public function test_a_hand_written_story_shows_in_progress_on_the_editorial_feed(): void
    {
        Queue::fake();

        $this->actingAs(User::factory()->create())->post(route('create.notes'), [
            'headline' => 'Agents report a run on HMO licences',
            'notes' => '- Borough is chasing unlicensed HMOs across three districts',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('editorial'))
            ->assertSee('In Progress')
            ->assertSee('writing from your notes');
    }

    private function fakeArticlePage(): void
    {
        Http::fake([
            'news.example.test/*' => Http::response(<<<'HTML'
                <html>
                    <head>
                        <title>Paywall | News Example</title>
                        <meta property="og:title" content="Council sets new deposit cap">
                        <meta name="description" content="Caps take effect in April.">
                    </head>
                    <body><p>Full article copy.</p></body>
                </html>
                HTML),
        ]);
    }
}
