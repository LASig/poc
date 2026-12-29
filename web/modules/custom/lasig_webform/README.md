# LA SIGGRAPH member forms (proof of concept)

A members-only registration form built with Webform. **Member registration**
(/form/member-registration) is a closed template: each event gets its own copy.
Members who open the template are sent to the event page.
Member-only events are rare (about once every two years) and their questions
change, so a copy per event keeps each event's questions and personal data separate.

## What the form always collects

- **Name** and **Email** of the signed-in member. They come from the member's
  account, are shown read-only, and are saved from the account even if the
  browser sends something else. To change them, the member edits their profile.

## What it may collect (remove what a registration doesn't need)

- Driver's license number
- Vehicle license plate
- Additional attendees: up to 3, each with a name and email. The member presses
  **Add an attendee** for each one; a row needs both a name and an email.
- Anything else: add it in the Webform UI (**Build** tab).

Driver's license and plate numbers are left out of every email.

## Who can use it

- **Register:** current members (the Member role, which expires with the
  membership) and administrators.
- **Signed-out visitors and non-members** see "Members only" with a sign-in link.
- **One registration per member.** A member can view and change their own
  registration from the link at the top of the form.
- **Results** (Structure » Webforms » Member registration » Results): administrators
  only. Download as CSV from there.

## Making a new registration

1. Structure » Webforms. On **Member registration**, open the operations menu and
   choose **Duplicate**. Give it a title, for example "Studio visit, March 2027".
2. On the copy's **Build** tab, delete the questions it doesn't need and add new
   ones. **Keep the elements `member_name` and `member_email`**: any form with
   those keys gets its name and email from the member's account.
3. **Settings » General**: the copy starts closed, like the template. Set its
   status to **Open** when the event is announced, or to **Scheduled** with open
   and close dates.
4. Test it: register once yourself, check the confirmation email, then delete
   your test submission from **Results**.
5. Link to the form's URL from the event page.

## After the event

Submissions are not deleted automatically, so don't leave driver's license and
plate numbers on the site:

1. If attendance records are needed, download the results (**Results » Download**)
   and store the file somewhere private. Leave out the driver's license and
   plate columns unless they are needed.
2. Delete the submissions: **Results » Clear**.
3. Set the copy's status to **Closed**, or delete the copy. Keep the template.

## Email

A confirmation goes to the member when they register and when they change their
registration. It lists their answers except the driver's license and plate numbers.
