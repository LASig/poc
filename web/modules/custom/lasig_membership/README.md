# LA SIGGRAPH membership (proof of concept)

Members are user accounts with the **Member** role, a **first and last name**,
and a **Membership expires** date. Members sign in with their email address,
and the site shows them as "First Last".

## Upload members

**People » Members » Upload members** (`/admin/people/members/import`).

1. Paste rows copied from a spreadsheet, or upload a CSV file (up to 2,000 rows).
   - With a header row, columns can be in any order. Recognised names include
     *First name*, *Last name*, *Name* (split into first and last; "Last, First"
     works), *Email* and *Expires* (also *Expiration*, *Expiry*, *Paid through*).
   - Without a header, the columns are first name, last name, email, then an
     optional expiration date.
   - Dates can be 2027-12-31, 12/31/2027, 12/31/27, Dec 31, 2027, or a
     spreadsheet day number.
2. Set **Membership expires**. The default is the end of the current month,
   one year on: any upload in December 2026 defaults to 2027-12-31. The
   length is a setting (12 months).
3. Options:
   - *Use a row's own date* (on): rows with a date in the file keep it.
   - *Let an earlier date replace a later one* (off): renewals never cut short
     time a member already has. Turn on to correct mistakes.
   - *Email new members a link to set their password* (off): uses core's
     "Welcome (new user created by administrator)" email. When off, accounts
     are made quietly and members use "Reset your password" the first time.
4. **Check the list** shows every row and what will happen: *New account*,
   *Renew*, or *Skip* with the reason (no name, bad email, unreadable date,
   or the same email twice). Nothing has changed yet.
5. **Create and renew** applies it in a batch, and opens the members list.

An email that already has an account is a renewal: the Member role is added,
the date is set, and names are filled in only where the account has none.
Blocked accounts stay blocked. Re-running the same upload is safe.

## Members list

**People » Members** (`/admin/people/members`): name, email, expiration,
status (current, ending within 30 days, expired) and account state, with
filters for each status.

## Expiry

Once a day, cron removes the Member role from anyone whose date has passed
(a membership runs through its expiration day). The account and its date are
kept, and a renewal upload gives the role back. Can be switched off at
**Configuration » People » Membership**.

Only users with *Manage members* or *Administer users* can change an
expiration date. Members can see their own on their profile.

## Discount codes

**People » Discount codes** (`/admin/people/members/codes`). Codes are for
membership fees only (events are free to members). They are made ahead of
time and work for a set period: a first and last day, at most 31 days apart
(a setting).

- **Single-use codes:** each works once. Enter a list of email addresses to
  make one code per person that works only with that address, or a number
  of codes to hand out. Codes look like `K7QM-3XPA` (no 0/O or 1/I/L), with
  an optional prefix.
- **A shared code** for a general promotion, such as `SIGGRAPH2027`: anyone
  can use it once per email address, optionally up to a total number of uses.
- **Gives:** a free membership, a percentage off, or an amount off.
- Each batch page lists its codes, who each is for, and who used them, with
  a CSV download for a mail merge and a button to withdraw the codes.
- Typing is forgiving: letter case, spaces and dashes are ignored.

**Using a code** (`/membership/redeem`): name, email and code. A
free-membership code makes the person a member at once (default length), or
adds the default length to a current membership counted from the end of its
expiration month. New members get the welcome email with a link to set a
password. Codes for a percentage or amount off are checked and explained but
can't be used until online sign-up with payment exists. Ten failed tries an
hour from one address are allowed, against guessing.

To open the page to the public, give *Redeem membership codes* to Anonymous
and Authenticated users. `drush lasig-membership:code-check CODE email`
checks a code without using it.

## Drush

```bash
vendor/bin/drush lasig-membership:import members.csv --dry-run
vendor/bin/drush lasig-membership:import members.csv --expires=2027-12-31
vendor/bin/drush lasig-membership:expire
```

## Not done yet

- What a Member can do or see on the site (the role has no permissions yet).
- Renewal reminder emails before a membership ends.
- Payments and online sign-up and renewal, where percentage and amount codes
  will be entered.
