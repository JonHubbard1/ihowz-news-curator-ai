<?php

namespace Tests\Feature;

use App\Jobs\ProcessStoryWithAi;
use App\Jobs\PublishToWordPress;
use App\Models\Story;
use App\Models\StoryAddition;
use App\Models\StoryEdit;
use App\Models\User;
use App\Services\AiFactoryService;
use App\Services\SourceConsentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class SourcedStatementConsentTest extends TestCase
{
    use RefreshDatabase;

    private const ARTICLE = '<p>The council will cap tenancy deposits at one month&rsquo;s rent from April.</p>'
        .'<p>Private deposits in the area already average £310, according to council data.</p>'
        .'<p>Landlords should update their paperwork before the change takes effect.</p>';

    public function test_publishing_is_blocked_while_a_statement_is_undecided(): void
    {
        Queue::fake();
        $story = $this->draftWithAddition();

        $this->actingAs(User::factory()->create())
            ->post(route('editorial.publish', $story))
            ->assertSessionHas('error');

        $this->assertSame(Story::STATUS_DRAFT, $story->fresh()->status);
        Queue::assertNotPushed(PublishToWordPress::class);
    }

    public function test_the_draft_screen_shows_each_statement_with_its_source(): void
    {
        $story = $this->draftWithAddition();

        $this->actingAs(User::factory()->create())
            ->get(route('editorial.show', $story))
            ->assertSee('Statements from outside your notes')
            ->assertSee('Private deposits in the area already average £310')
            ->assertSee('Council deposit scheme report, 2026')
            ->assertSee('https://council.example.test/deposits')
            ->assertSee('Publishing is locked')
            ->assertSee('Borough is chasing unlicensed HMOs');
    }

    public function test_the_draft_list_flags_a_story_that_needs_approval(): void
    {
        $this->draftWithAddition();

        $this->actingAs(User::factory()->create())
            ->get(route('editorial'))
            ->assertSee('Needs approval: 1 statement')
            ->assertSee('From my notes');
    }

    public function test_approving_a_statement_records_who_consented_and_unlocks_publishing(): void
    {
        Queue::fake();
        $story = $this->draftWithAddition();
        $editor = User::factory()->create();
        $addition = $story->additions()->sole();

        $this->actingAs($editor)
            ->post(route('editorial.additions', $story), ['decisions' => [$addition->id => 'keep']])
            ->assertSessionHas('success');

        $addition->refresh();
        $this->assertSame(StoryAddition::STATUS_APPROVED, $addition->status);
        $this->assertSame($editor->id, $addition->resolved_by);
        $this->assertNotNull($addition->resolved_at);
        $this->assertStringContainsString('average £310', $story->fresh()->article_text);

        $this->actingAs($editor)
            ->post(route('editorial.publish', $story))
            ->assertRedirect(route('editorial'));

        $this->assertSame(Story::STATUS_PUBLISHING, $story->fresh()->status);
        Queue::assertPushed(PublishToWordPress::class);
    }

    public function test_removing_a_statement_deletes_the_sentence_and_leaves_the_rest(): void
    {
        Queue::fake();
        $story = $this->draftWithAddition();
        $addition = $story->additions()->sole();

        $this->actingAs(User::factory()->create())
            ->post(route('editorial.additions', $story), ['decisions' => [$addition->id => 'remove']])
            ->assertSessionHas('success');

        $article = $story->fresh()->article_text;
        $this->assertStringNotContainsString('average £310', $article);
        $this->assertStringContainsString('cap tenancy deposits at one month', $article);
        $this->assertStringContainsString('Landlords should update their paperwork', $article);
        $this->assertSame(StoryAddition::STATUS_DECLINED, $addition->fresh()->status);
        $this->assertDatabaseHas('story_edits', [
            'story_id' => $story->id,
            'field' => 'article_text',
        ]);
    }

    public function test_a_statement_reworded_in_the_editor_stays_pending_until_it_is_deleted(): void
    {
        Queue::fake();
        $story = $this->draftWithAddition();
        $story->update(['article_text' => '<p>Deposit levels have climbed sharply this year.</p>']);
        $addition = $story->additions()->sole();

        $this->actingAs(User::factory()->create())
            ->post(route('editorial.additions', $story), ['decisions' => [$addition->id => 'remove']])
            ->assertSessionHas('error');

        $this->assertSame(StoryAddition::STATUS_PENDING, $addition->fresh()->status);
        $this->assertSame('<p>Deposit levels have climbed sharply this year.</p>', $story->fresh()->article_text);
        $this->assertSame(0, StoryEdit::count());
    }

    public function test_a_removed_statement_no_longer_blocks_publishing(): void
    {
        Queue::fake();
        $story = $this->draftWithAddition();
        $story->additions()->update(['status' => StoryAddition::STATUS_DECLINED]);

        $this->actingAs(User::factory()->create())
            ->post(route('editorial.publish', $story))
            ->assertSessionHas('success')
            ->assertRedirect(route('editorial'));

        $this->assertSame(Story::STATUS_PUBLISHING, $story->fresh()->status);
    }

    public function test_decisions_only_apply_to_the_current_draft(): void
    {
        $story = $this->draftWithAddition();
        $other = $this->draftWithAddition('https://example.test/other-story');
        $foreignAddition = $other->additions()->sole();

        $this->actingAs(User::factory()->create())
            ->post(route('editorial.additions', $story), ['decisions' => [$foreignAddition->id => 'keep']]);

        $this->assertSame(StoryAddition::STATUS_PENDING, $foreignAddition->fresh()->status);
        $this->assertSame(StoryAddition::STATUS_PENDING, $story->additions()->sole()->fresh()->status);
    }

    public function test_the_ai_factory_runs_the_notes_path_for_hand_written_stories(): void
    {
        $story = Story::create([
            'headline' => 'Agents report a run on HMO licences',
            'notes' => '- Borough is chasing unlicensed HMOs',
            'status' => Story::STATUS_USED,
            'origin' => Story::ORIGIN_NOTES,
        ]);

        $ai = $this->mock(AiFactoryService::class);
        $ai->shouldReceive('processFromNotes')
            ->once()
            ->with(Mockery::on(fn (Story $queued) => $queued->is($story)));
        $ai->shouldNotReceive('process');

        (new ProcessStoryWithAi($story->id))->handle($ai);
    }

    public function test_claims_still_match_when_quotes_and_entities_differ(): void
    {
        [$article, $matched] = app(SourceConsentService::class)
            ->removeClaim(self::ARTICLE, "The council will cap tenancy deposits at one month's rent from April.");

        $this->assertTrue($matched, 'A straight apostrophe should still find &rsquo; in the article.');
        $this->assertStringNotContainsString('cap tenancy deposits', $article);
        $this->assertStringContainsString('average £310', $article);
    }

    public function test_undecidable_input_is_reported_as_no_match(): void
    {
        [$article, $matched] = app(SourceConsentService::class)->removeClaim(self::ARTICLE, '');

        $this->assertFalse($matched);
        $this->assertSame(self::ARTICLE, $article);
    }

    private function draftWithAddition(string $url = 'https://example.test/notes-story'): Story
    {
        $story = Story::create([
            'url' => $url,
            'headline' => 'Deposit cap confirmed for April',
            'source' => 'Curator notes',
            'notes' => '- Borough is chasing unlicensed HMOs',
            'status' => Story::STATUS_DRAFT,
            'origin' => Story::ORIGIN_NOTES,
            'article_text' => self::ARTICLE,
        ]);

        StoryAddition::create([
            'story_id' => $story->id,
            'claim' => 'Private deposits in the area already average £310, according to council data.',
            'source' => 'Council deposit scheme report, 2026',
            'url' => 'https://council.example.test/deposits',
            'kind' => StoryAddition::KIND_REFERENCE,
            'status' => StoryAddition::STATUS_PENDING,
        ]);

        return $story;
    }
}
