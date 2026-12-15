<?php

/**
 * @copyright Copyright (c) John Henry Donovan
 */

namespace johnhenry\hiccup\console\controllers;

use craft\console\Controller;
use craft\elements\User;
use johnhenry\hiccup\helpers\ExceptionLogText;
use johnhenry\hiccup\Hiccup;
use johnhenry\hiccup\services\ErasureLog;
use johnhenry\hiccup\utilities\ErasePersonalData;
use Throwable;
use yii\base\InvalidArgumentException;
use yii\console\ExitCode;

/**
 * Erases what Hiccup holds about a user or an email address.
 *
 * Each erase is recorded in the erasure log as started from the console.
 *
 * @author John Henry Donovan <info@johnhenry.ie>
 * @since 1.0.0
 */
class UsersController extends Controller
{
    // =========================================================================
    // Public Properties
    // =========================================================================

    /**
     * @var int|string|null The id of the user to erase.
     */
    public int|string|null $user = null;

    /**
     * @var string|null The email address to erase.
     */
    public ?string $email = null;

    /**
     * @var bool Whether to print what would be erased without erasing it.
     */
    public bool $dryRun = false;

    /**
     * @var bool Whether to erase a user who still exists, keeping the account, without asking.
     */
    public bool $force = false;

    // =========================================================================
    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     *
     * @param string $actionID The action being run.
     * @return string[] The options the action accepts.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function options($actionID): array
    {
        $options = parent::options($actionID);

        if ($actionID === 'erase') {
            $options[] = 'user';
            $options[] = 'force';
        }

        if ($actionID === 'erase-email') {
            $options[] = 'email';
            $options[] = 'dryRun';
        }

        return $options;
    }

    /**
     * Deletes a user's affected-user rows and stored occurrences and lowers the user count on their errors.
     *
     * The recovery command for an erase that failed when the user was
     * deleted in Craft. Works for a user that no longer exists, using the ids
     * remembered when the user was deleted. For a user who still exists it
     * names them and asks first, or needs --force when not interactive; the
     * Hiccup Personal Data utility does the same for a user it finds by
     * email address.
     *
     * @return int The exit code.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionErase(): int
    {
        $userId = filter_var($this->user, FILTER_VALIDATE_INT);

        if ($userId === false || $userId < 1) {
            $this->stderr("Pass the id of the user with --user=<id>.\n");

            return ExitCode::USAGE;
        }

        $live = User::find()->id($userId)->status(null)->one();

        if ($live instanceof User) {
            $name = $this->_name($live);

            $this->stdout(sprintf(
                "User %d%s still exists. This erases what Hiccup holds for them and keeps the account. To erase the person, delete the user in Craft instead. If you can't, see %s\n",
                $userId,
                $name === null ? '' : ", $name,",
                ErasePersonalData::ERASURE_OPTIONS_URL,
            ));

            if (!$this->force) {
                if (!$this->interactive) {
                    $this->stderr("Nothing was changed. Pass --force to erase a user who still exists.\n");

                    return ExitCode::USAGE;
                }

                if (!$this->confirm('Erase what Hiccup holds for this user and keep the account?')) {
                    $this->stdout("Nothing was changed.\n");

                    return ExitCode::OK;
                }
            }
        }

        $exists = $live instanceof User || User::find()->id($userId)->status(null)->trashed(true)->exists();

        try {
            $deleted = Hiccup::getInstance()->getRetention()->eraseUserOnRequest($userId, ErasureLog::INITIATED_CONSOLE);
        } catch (Throwable $e) {
            $this->stderr('Could not erase the user: ' . ExceptionLogText::describe($e) . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        if (!$exists) {
            $this->stdout("User $userId not found; erased the rows still stored for that id.\n");
        }

        $this->stdout(sprintf(
            "Deleted %d affected-user row%s and %d occurrence%s.\n",
            $deleted['users'],
            $deleted['users'] === 1 ? '' : 's',
            $deleted['occurrences'],
            $deleted['occurrences'] === 1 ? '' : 's',
        ));

        return ExitCode::OK;
    }

    /**
     * Deletes the stored occurrences holding an email address and blanks it out of the error rows.
     *
     * Prints what matches first. With --dry-run it stops there. A user who
     * still exists with the address is named and their own rows are skipped,
     * since deleting them in Craft erases those, as does hiccup/users/erase
     * with --force; a trashed user with the address is erased too.
     *
     * @return int The exit code.
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    public function actionEraseEmail(): int
    {
        $email = trim((string)$this->email);
        $retention = Hiccup::getInstance()->getRetention();

        if ($email === '') {
            $this->stderr("Pass the address with --email=<address>.\n");

            return ExitCode::USAGE;
        }

        try {
            $preview = $retention->findByEmail($email);
        } catch (InvalidArgumentException) {
            $this->stderr("That is not a valid email address.\n");

            return ExitCode::USAGE;
        } catch (Throwable $e) {
            $this->stderr('Could not search for the address: ' . ExceptionLogText::describe($e) . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        foreach ($preview['liveUsers'] as $userId) {
            $this->stdout("User $userId has this address and still exists, so their own rows are skipped. Delete the user in Craft to erase those too, or keep the account and run hiccup/users/erase --user=$userId --force. See " . ErasePersonalData::ERASURE_OPTIONS_URL . "\n");
        }

        if ($preview['errors'] === []) {
            $this->stdout($preview['liveUsers'] === [] ? "Nothing stored matches that address.\n" : "Nothing else stored matches that address.\n");

            return ExitCode::OK;
        }

        $this->_printPreview($preview);

        if ($this->dryRun) {
            $this->stdout("Dry run: nothing was changed.\n");

            return ExitCode::OK;
        }

        try {
            $erased = $retention->eraseByEmail($email, ErasureLog::INITIATED_CONSOLE);
        } catch (Throwable $e) {
            $this->stderr('Could not erase the address: ' . ExceptionLogText::describe($e) . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(sprintf(
            "Deleted %d occurrence%s and touched %d error%s.\n",
            $erased['occurrences'],
            $erased['occurrences'] === 1 ? '' : 's',
            $erased['errorsTouched'],
            $erased['errorsTouched'] === 1 ? '' : 's',
        ));

        return ExitCode::OK;
    }

    // =========================================================================
    // Private Methods
    // =========================================================================

    /**
     * Returns the name a user is printed by, which is never an email address.
     *
     * A user with no full name goes by their username, unless the username is
     * an email address, as it is when email addresses are used as usernames.
     * Any name with an `@` in it counts as one, since a strict address check
     * misses internationalised addresses.
     *
     * @param User $user The user.
     * @return string|null The name, or null when there is none to print.
     *
     * @author John Henry Donovan
     * @since 1.0.0
     */
    private function _name(User $user): ?string
    {
        $name = trim((string)$user->fullName);

        if ($name === '') {
            $name = trim((string)$user->username);
        }

        if ($name === '' || str_contains($name, '@')) {
            return null;
        }

        return $name;
    }

    /**
     * Prints the errors an erase would touch, and what on each.
     *
     * @param array{errors: list<array{id: int, class: string, lastSeen: string, occurrences: int, message: bool, url: bool, details: bool, userUrls: bool, tags: int}>, occurrences: int, users: int, liveUsers: int[]} $preview The preview from `Retention::findByEmail()`.
     * @return void
     * @author John Henry Donovan <info@johnhenry.ie>
     * @since 1.0.0
     */
    private function _printPreview(array $preview): void
    {
        $this->stdout(sprintf(
            "Matches %d occurrence%s on %d error%s",
            $preview['occurrences'],
            $preview['occurrences'] === 1 ? '' : 's',
            count($preview['errors']),
            count($preview['errors']) === 1 ? '' : 's',
        ));

        if ($preview['users'] > 0) {
            $this->stdout(sprintf(', and the data of %d deleted user%s', $preview['users'], $preview['users'] === 1 ? '' : 's'));
        }

        $this->stdout(":\n");

        foreach ($preview['errors'] as $error) {
            $fields = array_keys(array_filter(['message' => $error['message'], 'URL' => $error['url'], 'latest cause chain or environment' => $error['details'], 'a user\'s last URL or referrer' => $error['userUrls']]));

            $this->stdout(sprintf(
                "  #%d %s (last seen %s UTC): %d occurrence%s%s%s\n",
                $error['id'],
                $error['class'],
                $error['lastSeen'],
                $error['occurrences'],
                $error['occurrences'] === 1 ? '' : 's',
                $fields === [] ? '' : '; ' . implode(' and ', $fields) . ' blanked',
                $error['tags'] === 0 ? '' : sprintf('; %d tag value%s deleted', $error['tags'], $error['tags'] === 1 ? '' : 's'),
            ));
        }
    }
}
