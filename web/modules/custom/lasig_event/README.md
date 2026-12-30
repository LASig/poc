# LA SIGGRAPH events (`lasig_event`)

Proof of concept for building LA ACM SIGGRAPH events from a few facts.

The editor enters **title, date and start time, notes, presenters and special
thanks**. The site then:

- writes the **flyer text** (front page and listings) and the **event
  description** with the site's AI provider, following one style guide for
  each. The flyer is engaging copy and may use bold and italic; the
  description persuades with accurate, specific facts. Both use only facts
  the editor gave and never state the event's own date or start time
  (other dates, such as a release date or a deadline, stay). And it
- fills the **agenda** from the start time with a fixed template, which the
  editor can then change freely.

Editors cannot type into the flyer text or the description. To change them
they change their notes or the presenters, or press **Write the text again**.
Every version is kept in the event's revisions, and each event stores a
generation record (provider, model, time, fingerprint of the inputs).

## Requirements

- Drupal 11.2 or later
- [AI](https://www.drupal.org/project/ai) with a provider for the "Chat"
  operation (Gemini or Anthropic), and
  [Inline Entity Form](https://www.drupal.org/project/inline_entity_form) 3.x

## Install

```bash
vendor/bin/drush pm:install lasig_event -y
```

This creates two content types, **Event** and **Presenter**, with their
fields, forms and displays. Then:

1. At `/admin/config/regional/settings`, set the default time zone to
   **America/Los_Angeles**. Agenda times use it.
2. At `/admin/config/ai/settings`, choose the default provider and model for
   **Chat**. The module uses whatever is set there.
3. Optionally, adjust the style guides, add example events and change the
   agenda template at `/admin/config/content/lasig-event`.

Uninstalling the module deletes both content types and all their content.

## How it works

| Field | Machine name | Who fills it |
| --- | --- | --- |
| Title | `title` | Editor |
| Date and start time | `field_event_start` | Editor |
| About this event (notes) | `field_event_notes` | Editor; never shown on the site |
| Presenters | `field_event_presenters` | Editor; pick or add a Presenter |
| Special thanks | `field_specialthanks` | Editor; shown as written |
| Flyer text | `field_flyer_description` | AI |
| Event description | `field_event_description` | AI |
| Agenda | `field_event_schedule` | Site from the template, then editor |
| Generation record | `field_generation_info` | Site |

On every save (`EventProcessor::presave()`):

- **Agenda.** If it is empty, or still exactly what the site last wrote, it is
  refilled from the start time. If the editor changed it, it is kept; if the
  start time also changed, the editor is asked to check the times.
- **Texts.** They are written again only when the inputs or the style
  settings changed since the last time, or when they are empty. So saving an
  event without changes does not change its text.

If the AI call fails, the event is still saved, with a message, and the
texts can be written later with the button.

**Pasted text.** Every field an editor fills is a plain-text box, so fonts,
styles and colors from Word never arrive, except the presenter bio. On save,
`InputCleaner` also removes what a paste can still carry: tags, Word's hidden
markup, invisible characters, unusual spaces and Symbol-font bullets.

**Presenter bio: bold, italics and links only.** The bio uses the **Bio** text
format, and no other: its editor has just Bold, Italic and Link, and the format
allows only paragraphs, line breaks, `<strong>`, `<em>` and `<a href>`. Pasting
from Word or a web page keeps the words, bold, italics and links (http, https
and mailto only); on save `InputCleaner::richBlock()` removes every other tag
and attribute and every font, size, color and style, turns `<b>`/`<i>` into
`<strong>`/`<em>` and headings or list items into paragraphs. The AI prompt
gets the bio as plain text.

**Thin input.** When the notes are under 80 words, or a presenter's bio is
under 25 words or has no job title or company, the editor sees a "More detail
needed" list on the form and a warning on save. The help text on the notes
and bio fields asks for generous detail.

The prompt (`EventTextGenerator::buildPrompt()`) sends the title, notes and
each presenter's name, job title, company and bio, plus the rules, style
guides and examples. It asks for JSON back. The event's date and time are
never sent, and the model is told not to write them: the page shows them from
the date field, so they cannot disagree with it. Other dates in the notes,
such as a release date or a submission deadline, are kept, and the texts may
say the event is on an unusual day ("Thursday, not the usual Tuesday"). Texts
that still state the event's own date or a clock time are kept, and a warning
goes to the log and the generation record.

## Drush commands

```bash
# Write the text again for every event, e.g. after changing a style guide.
vendor/bin/drush lasig-event:regenerate all

# Write it again for some events.
vendor/bin/drush lasig-event:regenerate 12,15

# Create the sample events (unpublished) from the repository's test file.
vendor/bin/drush lasig-event:load-samples scripts/sample-events.json
vendor/bin/drush lasig-event:load-samples scripts/sample-events.json --no-generate
```

## Rebuilding the whole test site

`scripts/build.sh` in the repository root reinstalls the site from
`config/sync` and loads the sample events. It erases the database, so it asks
first. Only `settings.php` and the AI key file are set up by hand.

## Licence

GPL-2.0-or-later, like Drupal.
