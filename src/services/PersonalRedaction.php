<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use johnhenry\hiccup\controllers\ErrorsController;
use johnhenry\hiccup\helpers\ErrorHeading;
use johnhenry\hiccup\helpers\RequestBody;
use johnhenry\hiccupcore\PersonalData;

/**
 * Masks personal information in what Hiccup shows or hands out, for a viewer who may not see it.
 *
 * Personal information goes with the permission to view the users an error
 * affected: a viewer who holds it sees what was stored, and anyone else sees
 * it masked by `PersonalData`. That covers email addresses, public IP
 * addresses, phone numbers in international form, and the values of fields,
 * parameters, headers and tags whose names say they hold personal details.
 *
 * Every method takes a copy of what was read and returns it masked; nothing
 * stored is ever written. Credentials are masked at capture, for everyone,
 * and their masks pass through untouched.
 *
 * @author John Henry Donovan
 * @since 1.0.0
 */
class PersonalRedaction extends Component
{
    // =========================================================================
    // Const Properties
    // =========================================================================

    /**
     * @var string[] The tag keys whose values are page paths, masked as addresses are.
     */
    public const PATH_TAG_KEYS = CredentialRedaction::PATH_TAG_KEYS;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * Returns whether a user may see personal information: whether they may view the users an error affected.
     *
     * @param User|null $user The user, or null for nobody signed in.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function canView(?User $user): bool
    {
        return $user !== null && $user->can(ErrorsController::PERMISSION_VIEW_USERS);
    }

    /**
     * Returns whether the signed-in user may see personal information.
     *
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function currentCanView(): bool
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $this->canView($user instanceof User ? $user : null);
    }

    /**
     * Masks free text, such as a message.
     *
     * @param string $text The text.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function text(string $text): string
    {
        return PersonalData::text($text);
    }

    /**
     * Masks an error as `Inbox::getError()` or `Inbox::getPage()` gives it: its message, address, previous exceptions and environment.
     *
     * Any key the row was read without is left out, as it was.
     *
     * @param array<string, mixed> $error The error.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function error(array $error): array
    {
        if (is_string($error['message'] ?? null)) {
            $error['message'] = PersonalData::text($error['message']);
        }

        if (is_string($error['url'] ?? null)) {
            $error['url'] = PersonalData::url($error['url']);
        }

        if (is_array($error['lastChain'] ?? null)) {
            $error['lastChain'] = $this->_chain($error['lastChain']);
        }

        if (is_array($error['lastContext'] ?? null)) {
            $error['lastContext'] = $this->_context($error['lastContext']);
        }

        return $error;
    }

    /**
     * Masks an occurrence as `Inbox::getOccurrence()` gives it: its message, address, previous exceptions, environment, tags and request.
     *
     * The user ID is kept, since the pane reads it to say someone was signed
     * in; who they were is shown only to a viewer who may see users.
     *
     * @param array<string, mixed> $occurrence The occurrence.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function occurrence(array $occurrence): array
    {
        $occurrence['message'] = PersonalData::text((string)($occurrence['message'] ?? ''));

        foreach (['url', 'path'] as $key) {
            if (is_string($occurrence[$key] ?? null)) {
                $occurrence[$key] = PersonalData::url($occurrence[$key]);
            }
        }

        if (is_array($occurrence['chain'] ?? null)) {
            $occurrence['chain'] = $this->_chain($occurrence['chain']);
        }

        if (is_array($occurrence['context'] ?? null)) {
            $occurrence['context'] = $this->_context($occurrence['context']);
        }

        if (is_array($occurrence['tags'] ?? null)) {
            $occurrence['tags'] = $this->_tags($occurrence['tags']);
        }

        if (is_array($occurrence['request'] ?? null)) {
            $occurrence['request'] = $this->request($occurrence['request']);
        }

        return $occurrence;
    }

    /**
     * Masks a stored request as `Inbox::getOccurrence()` decodes it, and lays its body out again.
     *
     * The address and headers are masked as `PersonalData` masks them. A
     * body of fields, JSON or form-encoded, is masked field by field and then
     * laid out by `RequestBody::format()`, so `bodyText` and `bodyHtml` show
     * the masked body. A body that is plain text is masked as free text, and
     * a withheld body is a placeholder, kept as it is. Upload file names are
     * masked as free text.
     *
     * @param array<string, mixed> $request The request.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function request(array $request): array
    {
        if (is_string($request['url'] ?? null)) {
            $request['url'] = PersonalData::url($request['url']);
        }

        if (is_array($request['headers'] ?? null)) {
            $request['headers'] = PersonalData::headers(array_map('strval', $request['headers']));
        }

        if (is_array($request['files'] ?? null)) {
            foreach ($request['files'] as $i => $file) {
                if (is_array($file) && is_string($file['name'] ?? null)) {
                    $request['files'][$i]['name'] = PersonalData::text($file['name']);
                }
            }
        }

        $withheld = ($request['bodyWithheld'] ?? false) === true;
        $body = $request['body'] ?? null;

        if ($withheld || $body === null || $body === '' || $body === []) {
            return $request;
        }

        if (is_string($body)) {
            $fields = RequestBody::parse($body);
            $body = $fields === null ? PersonalData::text($body) : PersonalData::fields($fields);
        } else {
            $body = PersonalData::fields($body);
        }

        $formatted = RequestBody::format($body, false);
        $request['body'] = $body;
        $request['bodyText'] = $formatted['text'];
        $request['bodyHtml'] = $formatted['html'];

        return $request;
    }

    /**
     * Masks one tag value.
     *
     * A page path is masked as an address. The value of a tag whose key is
     * personal, as `PersonalData::matchesName()` decides, is masked whole,
     * and any other value as free text.
     *
     * @param string $key The tag key.
     * @param string $value The tag value.
     * @return string
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function tagValue(string $key, string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (in_array($key, self::PATH_TAG_KEYS, true)) {
            return PersonalData::url($value);
        }

        return PersonalData::matchesName($key) && !PersonalData::isMasked($value) ? PersonalData::VALUE : PersonalData::text($value);
    }

    /**
     * Returns whether a viewer who may not see personal information may filter occurrences by a tag value.
     *
     * They may when masking leaves the key and value as they are, and the
     * value carries none of `PersonalData`'s masks, which no stored value
     * does. Otherwise a filter would say whether a value they cannot see
     * was recorded.
     *
     * @param string $key The tag key.
     * @param string $value The tag value.
     * @return bool
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function allowsTagFilter(string $key, string $value): bool
    {
        foreach (PersonalData::MARKERS as $marker) {
            if (str_contains($value, $marker) || str_contains($value, rawurlencode($marker))) {
                return false;
            }
        }

        return $this->tagValue($key, $value) === $value;
    }

    /**
     * Masks tag counts, such as `Inbox::getBreakdown()` gives, adding up the counts of values that read the same once masked.
     *
     * `masked` lists, by key, the values masking changed, which no filter
     * can name.
     *
     * @param array<string, array<string|int, int>> $counts Counts by value, keyed by tag key.
     * @return array{counts: array<string, array<string, int>>, masked: array<string, list<string>>}
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function tagCounts(array $counts): array
    {
        $masked = [];

        foreach ($counts as $key => $values) {
            $merged = [];

            foreach ($values as $value => $count) {
                $value = (string)$value;
                $shown = $this->tagValue((string)$key, $value);
                $merged[$shown] = ($merged[$shown] ?? 0) + $count;

                if ($shown !== $value) {
                    $masked[$key][$shown] = $shown;
                }
            }

            // A merged value may now outrank the ones above it; the sort is stable, so ties keep their order.
            arsort($merged);
            $counts[$key] = $merged;
        }

        return ['counts' => $counts, 'masked' => array_map('array_values', $masked)];
    }

    /**
     * Masks the dashboard widget's rows, as `Inbox::getWidgetData()` gives them: each message, and the heading made from it.
     *
     * @param array<int, array<string, mixed>> $rows The rows.
     * @return array<int, array<string, mixed>>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    public function widgetRows(array $rows): array
    {
        foreach ($rows as $i => $row) {
            $message = PersonalData::text((string)($row['message'] ?? ''));
            $rows[$i]['message'] = $message;
            $rows[$i]['heading'] = ErrorHeading::errorHeading(['class' => (string)($row['class'] ?? ''), 'message' => $message]);
        }

        return $rows;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Masks the messages in an exception chain.
     *
     * @param array<int, mixed> $chain The previous exceptions.
     * @return array<int, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _chain(array $chain): array
    {
        foreach ($chain as $i => $link) {
            if (is_array($link) && is_string($link['message'] ?? null)) {
                $chain[$i]['message'] = PersonalData::text($link['message']);
            }
        }

        return $chain;
    }

    /**
     * Masks the parts of a recorded environment that carry text from the site: a queue job's description and a console command's arguments.
     *
     * @param array<string, mixed> $context The environment.
     * @return array<string, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _context(array $context): array
    {
        if (is_array($context['job'] ?? null) && is_string($context['job']['description'] ?? null)) {
            $context['job']['description'] = PersonalData::text($context['job']['description']);
        }

        if (is_array($context['command'] ?? null) && is_array($context['command']['arguments'] ?? null)) {
            $context['command']['arguments'] = array_map(
                fn(mixed $argument): mixed => is_string($argument) ? PersonalData::text($argument) : $argument,
                $context['command']['arguments'],
            );
        }

        return $context;
    }

    /**
     * Masks an occurrence's tags: lists of values keyed by tag key.
     *
     * @param array<string|int, mixed> $tags The tags.
     * @return array<string|int, mixed>
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _tags(array $tags): array
    {
        foreach ($tags as $key => $values) {
            if (is_array($values)) {
                $tags[$key] = array_map(fn(mixed $value): mixed => is_string($value) ? $this->tagValue((string)$key, $value) : $value, $values);
            }
        }

        return $tags;
    }
}
