# Release Notes for Hiccup

## 1.0.0-beta.2 - 2026-12-17

### Added
- PHP fatal errors, such as a page running out of memory or time, are now recorded

### Changed
- Hiccup now requires Craft CMS 5.8 or later
- Copy for AI now keeps web addresses in error messages, with any credentials in them masked

### Fixed
- Hiccup now records errors and opens its inbox on older versions of Craft, such as 5.8, where a library it needs was missing
- On PostgreSQL, an alert held back by the cooldown now goes out when the cooldown ends
- Alerts now go out for an error that happens partway through saving something, such as a page that runs out of memory while saving an entry
- A queue job that runs out of memory or is killed partway now shows up under its own name, instead of every such job sharing one error
- **Logged errors from all plugins** now picks up plugins that log under a class name, such as SEOmatic and Craft Commerce, so expect more errors if you have it on
- Errors logged under a plugin's class name are now put down to that plugin instead of Site code
- The Static cache panel no longer says an enquiry was lost when the failed post may have been spam
- The Static cache panel no longer gives caching advice for Formie forms that refresh their own tokens

## 1.0.0-beta.1 - 2026-12-15

### Added
- Initial release
