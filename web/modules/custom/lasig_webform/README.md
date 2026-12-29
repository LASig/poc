# LA SIGGRAPH member forms (proof of concept)

A members-only registration form built with Webform, at **/form/member-registration**.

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
3. **Settings » General**: set the open and close dates if registration has a window.
4. Share the form's URL, or link to it from the event.

## Removing personal data afterwards

Submissions are not deleted automatically. After the event, delete them from
**Results** (Clear), or set **Settings » Submissions » Purge** for that form.

## Email

A confirmation goes to the member when they register and when they change their
registration. It lists their answers except the driver's license and plate numbers.
