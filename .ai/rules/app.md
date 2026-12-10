---
paths:
  - 'app/**'
---

# App

## Hand-created stories carry an origin and need statement-level consent
Stories have origin discovered|url|notes; stories.url is nullable because notes-based articles have no source page. AiFactoryService::processFromNotes must record every statement beyond the curator's notes as a StoryAddition with its source. EditorialController::publish refuses while any addition is pending, and SourceConsentService deletes declined claims from article_text — an unmatched claim stays pending rather than being quietly kept, so never relax that. TriageStatsService excludes url/notes origins from keyword accept rates because a hand-picked story says nothing about a search phrase.
