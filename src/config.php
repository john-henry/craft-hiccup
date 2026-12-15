<?php

/**
 * Hiccup configuration
 *
 * Copy this file to config/hiccup.php in your project to pin any plugin
 * setting from code. Values set here take precedence over the control panel
 * settings screen, where the matching field is shown greyed out. Uncomment
 * only the keys you want to fix; anything left commented stays editable in the
 * control panel.
 *
 * Most keys below show their own default, so uncommenting one changes nothing
 * until you edit the value. The ones whose default is empty show an example
 * instead: uncomment one of those as it stands and you have set it to what the
 * example says.
 *
 * ignoredExceptions and editorLink can only be set here.
 */

return [
    // General
    // -------------------------------------------------------------------------
    // The name shown in the control panel navigation and on the inbox pages,
    // up to 64 characters, without < or >. Empty shows "Hiccup".
    // 'pluginName' => '',

    // Recording
    // -------------------------------------------------------------------------
    // Record errors at all. Off stops everything, including errors other
    // plugins report and log capture.
    // 'enabled' => true,

    // Record errors thrown by console commands. Unknown commands and bad
    // options are never recorded.
    // 'captureConsole' => true,

    // Record a queue job's error once the job has failed for good.
    // 'captureQueue' => true,

    // Record errors that happen while someone uses the control panel,
    // including saving entries and running utilities. Front-end action
    // requests, console commands, queue jobs and log capture are not affected.
    // 'recordCpErrors' => true,

    // Record 403s for signed-in users. Anonymous 403s are never recorded.
    // 'recordUser403s' => true,

    // Record form submissions rejected by the CSRF check, usually a stale
    // token on a statically cached page. What was submitted is kept with the
    // request details when storeRequestDetails is on, credentials masked.
    // 'recordCsrfFailures' => false,

    // Keep the address, headers, body, upload names and user agent of each
    // web request that hit an error, on this server only. Passwords, cookies,
    // tokens, API keys and card details are masked; names, email addresses
    // and proxy headers carrying the visitor's IP address are kept. Shown only
    // with the hiccup:view-request permission. Never sent in alerts or
    // GitHub issues; Copy for AI adds the stored headers and body for people
    // with that permission, and so do MCP results while
    // mcpIncludeRequestDetails is on.
    // 'storeRequestDetails' => true,

    // How many of an error's most recent occurrences are kept, each with its
    // own trace, environment and request. 1 to 500. Counts cover every
    // recorded occurrence, but not those the per-minute limits drop.
    // 'occurrencesPerError' => 50,

    // Record error-level log messages from every installed plugin, under each
    // plugin's handle as its log category, as well as captureLogCategories.
    // Plugins installed later are picked up too. Expect some noise.
    // 'captureAllPluginLogs' => false,

    // Log categories whose error-level messages are recorded, as exact names
    // or a prefix ending in *.
    // 'captureLogCategories' => ['blitz', 'seomatic', 'commerce*'],

    // Exception classes never recorded, along with their subclasses.
    // 'ignoredExceptions' => [
    //     'craft\errors\SiteNotFoundException',
    // ],

    // Alerts
    // -------------------------------------------------------------------------
    // Email addresses and environment variables, separated by commas. A
    // variable can hold one address or a comma separated list. Empty sends no
    // alerts.
    // 'alertRecipients' => '$HICCUP_ALERTS',

    // The name of an environment variable holding a Slack incoming webhook
    // URL, https://hooks.slack.com/services/..., which alerts are also posted
    // to. Never the URL itself: anyone who has it can post to the channel.
    // A name ending in _SECRET keeps Craft from showing its value in the
    // control panel. Empty posts nothing.
    // 'slackWebhookUrl' => '$HICCUP_SLACK_WEBHOOK_SECRET',

    // The least time between two alerts for the same error, in minutes.
    // 'alertCooldownMinutes' => 60,

    // GitHub
    // -------------------------------------------------------------------------
    // Let people with the permission file an error as a GitHub issue.
    // 'githubEnabled' => false,

    // The repository issues go into, as owner/name.
    // 'githubRepository' => 'acme/website',

    // The name of an environment variable holding a fine-grained token with
    // read and write access to Issues on that repository. Never the token.
    // 'githubToken' => '$GITHUB_HICCUP_TOKEN',

    // Labels a new issue gets, separated by commas.
    // 'githubLabels' => 'bug, hiccup',

    // Data and limits
    // -------------------------------------------------------------------------
    // Days before resolved errors, day counts, affected-user rows and stored
    // occurrences are deleted. Unresolved and snoozed errors are kept however
    // old. 1 to 3650.
    // 'retentionDays' => 90,

    // Days an entry in the erasure log is kept. 1 to 3650.
    // 'erasureLogDays' => 90,

    // The most occurrences of one error recorded in a minute.
    // 'maxPerErrorPerMinute' => 30,

    // The most occurrences of all errors together recorded in a minute.
    // 'maxPerMinute' => 300,

    // Offer the Hiccup tools through Craft's own MCP server, so coding
    // assistants can read errors and resolve, snooze and reopen them. Needs
    // Craft 5.12.1 or later. Assistants that connect over HTTP also need
    // Craft's MCP server turned on in Settings, then MCP; the craft mcp/serve
    // console command works without it. Each person gets only the tools
    // their permissions allow.
    // 'mcpEnabled' => true,

    // Add an occurrence's stored request method, headers and body to MCP
    // results, for people with the hiccup:view-request permission. The
    // results go to whatever service the assistant uses.
    // 'mcpIncludeRequestDetails' => false,

    // Editor link
    // -------------------------------------------------------------------------
    // Not a setting: the editor link "Open in editor" uses for anyone who has
    // not set their own. Keys: kind, project, distro, from, to, template. Each
    // value can be an environment variable, and an environment without the
    // kind variable has no default. One that fails the dialog's checks is
    // ignored, with a warning in the log.
    // 'editorLink' => [
    //     'kind' => '$HICCUP_EDITOR',
    //     'project' => '$HICCUP_EDITOR_PROJECT',
    //     'to' => '$HICCUP_EDITOR_PATH',
    // ],
];
