# LA SIGGRAPH calendar (`lasig_calendar`)

Proof of concept for the community calendar: an EC member gives a web
address or pastes an event announcement email, and the site adds the event
and each of its deadlines to the calendar.

## Web pages

Give the event's page, or a page that links to it (a chapter's home page, an
events listing, a newsletter). The site fetches the page, and a small model
decides whether it is an event page or a hub. From a hub it follows the link
to each upcoming event's own page ("Read more" or the title, never "View all"),
up to **2 links deep** and **5 events** per address (both settings). Each event
page is then screened and extracted like an email; the page itself is the
more-info link if it names no other. An email that is only a link is handled
the same way.

Pages are fetched only over http(s), from hosts that resolve to public
addresses (no localhost or private networks), with at most 5 redirects, 15
seconds and 2 MB each. A page already processed (same address) is skipped
unless "Process again" is ticked.

## Sources and publishing

| Source | Legitimacy check | Published automatically? |
| --- | --- | --- |
| Pre-approved sites (setting; default `siggraph.org` and `lasiggraph.org`, subdomains included), and events reached by following their links | No | Yes, when complete |
| Pasted emails (assumed good) | No | Never; review and publish |
| Other web addresses | Yes | Never; review and publish |

A pasted email that leaves details out but links to the event's site (as IEEE
announcements usually do) has that page read, and the event is extracted from
the email and the page together.

**Changed dates.** A later announcement updates the items an earlier one
created, as a new revision: a main event is matched by its more-info link or
title; a deadline by its key (for example `papers-due`) under the same event.

**Past dates** stay on the calendar; the month view opens on the current month.

**A mailbox** feeding emails in automatically is planned; screening stays in
the code for it.

## How an email is processed (details)

1. **Clean and fingerprint.** The text is cleaned (see `lasig_event`'s
   `InputCleaner`) and fingerprinted, ignoring spacing, case and quoted reply
   lines. An email seen before is not processed again, including one judged
   not legitimate, unless **Process again** is ticked.
2. **Screen** (other web addresses only, and later the mailbox) with a small model: is this a legitimate, relevant event?
   - Not legitimate (medium or high confidence): nothing is added; the email
     is flagged so it is never processed again.
   - Unsure (low confidence): nothing is added; marked "needs review".
3. **Extract** with a more capable model: the main event, plus every dated
   milestone (submission deadlines, notification dates, early-bird rates).
4. **Create or update a Community event for each item.** An item is
   **published** only when it comes from a pre-approved site and has every
   required field (title, date, description, location, more-info link).
   Otherwise it is saved unpublished, with any missing fields listed. A date
   with no time becomes an all-day item.

Every email gets a **Calendar email** record (never published): verdict,
reason, models used and what they returned.

## Time zones

Times are stored from the zone the email states (an IANA name, an offset such
as `+02:00`, or `AoE`), shown in Pacific time, with the original zone kept in
"Original time zone". A time with no zone is taken as Pacific and labelled so.

## Setup

1. `composer require drupal/calendar_view` (month grid), then
   `vendor/bin/drush pm:install lasig_calendar calendar_view -y`.
2. Optional: choose separate models for screening and extraction at
   `/admin/config/content/lasig-calendar`. Empty means the default chat model.
3. Build the month view (see below) and export the configuration.

## Use

**Content → Add to calendar from an email** (`/admin/content/calendar-email`).
Give a web page address, or paste the email including its Subject line.

## Month view

Built once in the Views UI (Structure → Views → Add view):

- Show **Content** of type **All**; create a **page** at `/calendar` and
  choose Calendar View's **month** calendar as the display format; show all
  items (no limit).
- Filter criteria: Published = Yes; Content type is one of **Event**,
  **Community event**.
- Fields: Title (linked to content), **Event: Date and start time**
  (`field_event_start`) and **Community event: Date and time**
  (`field_ce_start`). Leave both date fields visible or hidden as you prefer.
- Format settings: choose both date fields as the calendar's date fields.
- Pager: **Navigation by month**. Advanced → Use AJAX: Yes.
- Save, then `vendor/bin/drush config:export -y` and commit.
