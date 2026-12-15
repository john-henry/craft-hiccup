// Settings screen: "Send a test alert" posts what is in the Recipients field
// now, saved or not, and "Send a test message to Slack" what is in the Slack
// webhook URL field; each reports the result as a Craft notice or error. The
// server reads the config file value instead when one sets the field.
//
// The tab panes are prefixed `hc-settings-` because `#alerts` is already
// Craft's system alerts banner, so a short link such as `settings#alerts` is
// mapped to its tab here. After a failed save the first tab with an error
// wins over any link, since the URL still carries the tab that was open.
(function() {
    'use strict';

    var TAB_PREFIX = 'hc-settings-';

    function initTabs() {
        var manager = window.Craft && Craft.cp ? Craft.cp.tabManager : null;

        if (!manager) {
            return;
        }

        var errorTab = manager.$tabs.filter('.error').first();

        if (errorTab.length) {
            if (!manager.$selectedTab || manager.$selectedTab[0] !== errorTab[0]) {
                manager.selectTab(errorTab, false);
            }

            return;
        }

        var hash = window.LOCATION_HASH;

        if (!hash || hash.indexOf(TAB_PREFIX) === 0) {
            return;
        }

        var tab = manager.$tabs.filter(function() {
            return this.getAttribute('href') === '#' + TAB_PREFIX + hash;
        });

        if (tab.length) {
            manager.selectTab(tab, false);
        }
    }

    function t(message, params) {
        return Craft.t('hiccup', message, params);
    }

    function csrf() {
        return {
            name: (window.Craft && window.Craft.csrfTokenName) || window.csrfTokenName,
            value: (window.Craft && window.Craft.csrfTokenValue) || window.csrfTokenValue,
        };
    }

    function send(action, name, value) {
        var body = new FormData();
        var token = csrf();

        if (value !== null) {
            body.append(name, value);
        }

        body.append(token.name, token.value);

        return fetch(Craft.getActionUrl(action), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            body: body,
        }).then(function(response) {
            return response
                .json()
                .catch(function() {
                    return {};
                })
                .then(function(data) {
                    if (!response.ok || !data.success) {
                        throw new Error(data.error || t('Something went wrong. Try again.'));
                    }

                    return data;
                });
        });
    }

    // Each test button posts one field to its action and says what was sent.
    var TESTS = {
        'hc-test-alert': {
            action: 'hiccup/settings/send-test-alert',
            name: 'alertRecipients',
            notice: function(data) {
                return t('{count, plural, =1{Test alert sent to # address.} other{Test alert sent to # addresses.}}', {
                    count: data.sent,
                });
            },
        },
        'hc-test-slack': {
            action: 'hiccup/settings/send-test-slack',
            name: 'slackWebhookUrl',
            notice: function() {
                return t('Test message sent to Slack.');
            },
        },
    };

    function init(button, test) {
        // Garnish.MultiFunctionBtn gives Craft's own spinner state and busy announcement.
        var state = new Garnish.MultiFunctionBtn(button);
        var busy = false;

        button.addEventListener('click', function() {
            if (busy || button.disabled) {
                return;
            }

            var field = document.querySelector('[name="settings[' + test.name + ']"]');

            busy = true;
            state.busyEvent();

            send(test.action, test.name, field ? field.value : null)
                .then(function(data) {
                    Craft.cp.displayNotice(test.notice(data));
                })
                .catch(function(error) {
                    Craft.cp.displayError(error.message);
                })
                .then(function() {
                    busy = false;
                    state.endBusyState();
                });
        });
    }

    function initAll() {
        initTabs();

        Object.keys(TESTS).forEach(function(attribute) {
            document.querySelectorAll('[data-' + attribute + ']').forEach(function(button) {
                init(button, TESTS[attribute]);
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
})();
