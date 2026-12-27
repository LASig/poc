# LA SIGGRAPH registration pages (proof of concept)

Creates and updates an event's **Zoom** registration page and **Eventbrite**
event, using the chapter accounts. Everything comes from what the event already
has: title, start, agenda, flyer text, description, and three new fields:

| Field | Use |
|---|---|
| Format | Online, In person, or Hybrid. Online events are marked online on Eventbrite and need no venue. Hybrid events' Eventbrite page links to the Zoom registration. |
| Venue | In-person and hybrid only. Venue name, then the street, then `City, ST 90000` on the last line. |
| Ticket limit | Free Eventbrite tickets. Empty means the site default (100). |

## How it works

* Each event gets a **Registration** tab with one button per service:
  *Create the Zoom webinar* and *Create the Eventbrite event*. The buttons
  are off until the event has a future start, flyer text and (if not online)
  a valid venue. The tab also shows exactly what will be sent.
* **Zoom:** a webinar (or a meeting, in the settings) with registration
  approved automatically. Registration opens at once; Zoom sends registrants
  the join link. The agenda box carries the flyer text, the description and
  a link to the event page (Zoom allows 2,000 characters).
* **Eventbrite:** a **draft** event with free tickets, the venue, a summary
  (the flyer's opening, up to 140 characters) and a description made of the
  flyer text, the event description, the agenda in Pacific time, and links.
  Someone checks it and publishes it on Eventbrite.
* **Length** runs to the last time in the agenda (7:00 pm to "9:00 pm End"
  is 120 minutes), else two hours.
* **Changes:** once a page exists, saving the event sends what changed
  (only the parts that changed: event, venue, tickets or description). Turn
  this off in the settings to update only with the button.
* **Event page:** a "Register" list shows *Register on Zoom* as soon as the
  webinar exists, and *Get tickets on Eventbrite* only once the Eventbrite
  event is live (the tab's *Check status* button picks that up).
* **Unlink** forgets a page on the site so a new one can be made. Nothing is
  ever deleted on Zoom or Eventbrite.
* What was made for each event is kept in the key-value store, not in node
  fields, so creating or updating a page never saves the node.

## Setting up the accounts

Secrets never go in settings, the database or Git. Each goes in a file
in `~/keys`, in the home folder and outside every web root, read through a Key.
Don't use `~/etc`: on cPanel it holds the account's email settings, and
changing its permissions breaks mail.

### Zoom (account administrator)

1. In the Zoom App Marketplace: **Develop » Build App » Server-to-Server
   OAuth app**. Name it, for example, "lasiggraph.org registration".
2. Copy the **Account ID**, **Client ID** and **Client secret**.
3. Under **Scopes**, add create, update and read for webinars (or meetings),
   and read for users. In the scope picker these are
   `webinar:write:webinar:admin`, `webinar:update:webinar:admin`,
   `webinar:read:webinar:admin` and `user:read:user:admin` (meetings:
   the same with `meeting`). If one is missing, the site's error names it.
4. **Activate** the app.
5. The webinar host needs the Webinars add-on. Use their email address as
   the Host in the settings, or `me` for the user who made the app.

### Eventbrite (account administrator)

1. Signed in as the chapter account: **Account settings » Developer links »
   API keys**, create a key, and copy its **private token**.
2. The organization ID is listed by `drush lasig-registration:check`.

### On the server

```bash
mkdir -p ~/keys && chmod 700 ~/keys
nano ~/keys/zoom.secret.key        # paste the Zoom client secret, save
nano ~/keys/eventbrite.token.key   # paste the Eventbrite private token, save
chmod 600 ~/keys/*.key
```

Then at **Configuration » System » Keys** add two keys (type
Authentication, provider File, *Strip trailing line breaks* ticked) pointing
at `/home/lasadmin/keys/zoom.secret.key` and `/home/lasadmin/keys/eventbrite.token.key`, and at
**Configuration » Web services » Zoom and Eventbrite registration** enter the
Zoom account ID and client ID, choose the two keys, and save. Then:

```bash
cd ~/public/poc
vendor/bin/drush lasig-registration:check      # tests both accounts, lists Eventbrite organizations
vendor/bin/drush lasig-registration:preview 12 # what would be sent for event 12, nothing sent
vendor/bin/drush lasig-registration:push 12 zoom
vendor/bin/drush lasig-registration:push 12 eventbrite
```

## Testing

Use an event with a future date. Create both pages from the Registration tab,
look at them on Zoom and Eventbrite, change the flyer or the ticket limit and
save, and check that the pages followed. Delete the test webinar and the
draft on Zoom and Eventbrite afterwards.

## Not done yet

* Presenters as Zoom panelists, and the event picture on Eventbrite.
* Paid tickets, several ticket types, or registration closing early.
* Cancelling: unpublish or delete on Zoom and Eventbrite by hand.
