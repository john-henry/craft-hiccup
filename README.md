[![Stable Version](https://img.shields.io/packagist/v/johnhenry/craft-hiccup?label=stable&style=for-the-badge)](https://packagist.org/packages/johnhenry/craft-hiccup)
[![Static Badge](https://img.shields.io/badge/plugin-store?style=for-the-badge&logo=craftcms&logoColor=white&logoSize=auto&label=Craft%20Plugin%20Store&labelColor=%23E5422B)](https://plugins.craftcms.com/hiccup?craft5)

![Hiccup](https://johnhenry.ie/images/plugins/promos/hiccup/1.png)

# Hiccup for Craft CMS

Error monitoring for Craft CMS. Every site has its hiccups.

Know what broke. Know who it affected. Know where to fix it.

Hiccup is self-hosted error monitoring for Craft CMS 5. Your site throws errors you never hear
about, so it gathers them into one inbox in the control panel, one row per bug, and shows you how
often each one happens, who it hit and which plugin it came from. All of it stays in your own
database.

## The thinking behind it

Craft's log files have everything in them, but nobody reads a log file until something is already on
fire. And the hosted error trackers want your users' details on their servers, and a price for every
event.

Hiccup sits in between. It groups each error by its class and the line of your own code it came
through, so a bug that fires a thousand times is one row with a count, pointing at something you can
fix. It keeps the last few occurrences of each one, with what the visitor sent, so you can see what
actually happened, and it masks passwords, tokens and card numbers before any of it is stored. It
notes which signed-in users hit it, by their user ID only, and reads their names from Craft when you
look, so deleting a user takes them out of it. None of that leaves the server: the alert emails carry
the class, the location and the counts, and never a message, a page address or anything about a
person.

Most of the errors on a Craft site come from a plugin rather than your own code, so every error is
matched against your installed plugins and modules, and you can see at a glance whose it is.

## What it records

- Uncaught exceptions on web requests that end in a server error
- PHP fatal errors, such as a page running out of memory or time
- 403s for signed-in users, who should be able to get in and can't
- Errors from console commands, and queue jobs that have failed for good
- Form submissions turned away by the CSRF check, usually a stale token on a statically cached page,
  if you turn it on
- Errors that plugins catch and only write to the log, from every plugin or the log categories you
  name, if you turn it on
- Exceptions other plugins and modules report themselves

404s, anonymous 403s, other 4xx errors and maintenance mode 503s are left out, and you can ignore any
exception class you like.

## What you get

- An inbox with Unresolved, Snoozed, Resolved and All tabs, search as you type, a plugin filter, a
  site menu, sorting and bulk actions, a bar for each of the last 14 days on every row, and a badge
  in the navigation with the unresolved count
- A resolved error that happens again comes back by itself, marked Reopened
- A page for every error: its impact, with a chart of up to 30 days, the stack trace with your own code shown and
  the vendor code folded away, the users it hit with their groups and plan, a breakdown by page,
  plan, group, site, browser and OS, the environment with a Copy button, and an activity log
- The last 50 occurrences of each error to step through and filter, each with its own trace and
  environment, and for web requests the headers, form fields and user agent behind it, credentials
  masked and shown only to people with their own permission
- Each visitor put down as a signed-in user, a likely human, a possible bot or a bot, with the
  reasons, and a tick box to hide the errors only bots have hit
- An Error history screen on every user account, so when somebody says the site is broken you can
  see what they ran into, how often and on which page, and open the error at their own occurrence
- Alert emails when an error is new or comes back, with a cooldown, nothing personal in them, and
  Resolve and Snooze buttons that ask you to confirm in the control panel
- The same alerts in a Slack channel, if you add a webhook
- A Create GitHub issue button, off until you turn it on, that shows you everything before it goes,
  with the code around the failing lines and any credentials in it masked
- A Copy for AI button that puts a prompt on your clipboard and sends nothing anywhere
- Tools for Craft's own MCP server (Craft 5.12.1 or later), so a coding assistant you connect can read
  the errors and resolve them, within your own permissions
- A Static cache panel on failed form submissions, with the Blitz fix spelled out
- Events, a `report()` method and public read methods for plugins that want to work with it, without
  having to require it

## Keeping people's data in hand

An error tracker ends up holding bits of what your visitors sent, so Hiccup gives you the controls
to manage that yourself:

- **A retention period you set.** Occurrences, request details and a user's details on an error go
  once they're older than it, 90 days unless you change it.
- **Clean-up when a user is deleted.** Delete someone in Craft, to the trash or for good, and what
  Hiccup held about them goes with them. The error counts stay, since a number holds nothing
  personal.
- **Remaining data found for you.** If anything is left behind for a deleted user, say because
  Hiccup was off at the time, the Hiccup Personal Data utility lists it with one button to erase it.
- **Search by email address.** Put in an address and it searches the diagnostic data Hiccup still
  holds, signed in or not, and shows you the matches to review before you erase anything.
- **Erase someone's history and keep their account.** For a customer whose account has to stay,
  you can erase what Hiccup holds on them without touching the Craft account.

Every erase is noted in a short log that says what was done and by whom, and nothing about the
person. The address you search for is never stored or logged.

## Documentation

Full documentation is at [johnhenry.ie/plugins/hiccup/docs](https://johnhenry.ie/plugins/hiccup/docs/getting-started/overview).

## Requirements

- Craft CMS 5.8 or later
- PHP 8.2 or later
- MySQL or PostgreSQL

Craft Commerce is optional. With it installed, the errors a customer hits also note their cart,
order and subscription plan.

## Accessibility

How accessible the plugin is, what's been checked, and how to report a problem are all in the [accessibility statement](https://johnhenry.ie/plugins/hiccup/docs/extra/accessibility).

## Support

Need a hand? Open an issue on the [GitHub Issues page](https://github.com/john-henry/craft-hiccup/issues).

## License

Proprietary. Copyright (c) 2026 John Henry Donovan. See [LICENSE.md](https://github.com/john-henry/craft-hiccup/blob/craft-5/LICENSE.md) for the terms.

The core library it's built on, `johnhenry/hiccup-core`, stays under the MIT License.

---

<a href="https://johnhenry.ie/plugins/" target="_blank">
    <img height="46" src="https://johnhenry.ie/images/plugins/logo.svg" alt="John Henry - Craft CMS Plugins">
</a>
