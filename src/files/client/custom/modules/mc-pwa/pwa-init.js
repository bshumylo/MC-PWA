/**
 * MC PWA – client bootstrap.
 *
 * Loaded on every page (login page included). Responsibilities:
 *  1. Inject the web-app manifest and meta tags (installability).
 *  2. Register the service worker (push + offline fallback).
 *  3. Subscribe the logged-in user to Web Push.
 *  4. Report anonymous installation statistics (if enabled by admin).
 */
(function () {
    'use strict';

    // ------------------------------------------------------------------
    // 0. Login and logout
    // ------------------------------------------------------------------

    // The CRM calls App/user when the app starts with a session and when the user logs in,
    // and App/destroyAuthToken on logout. The scripts of this extension wait for these
    // events, so nothing is sent while the login page is open.
    // window.mcPwaAuth is also read by pwa-bottom-bar.js.
    var auth = window.mcPwaAuth;

    if (!auth) {
        auth = window.mcPwaAuth = {loggedIn: false, userId: null};

        var openRequest = XMLHttpRequest.prototype.open;

        XMLHttpRequest.prototype.open = function (method, url) {
            try {
                var path = String(url);

                if (path.indexOf('App/destroyAuthToken') !== -1) {
                    auth.loggedIn = false;
                    auth.userId = null;

                    window.dispatchEvent(new Event('mc-pwa:logout'));
                } else if (/(^|\/)App\/user(\?|$)/.test(path)) {
                    var xhr = this;

                    xhr.addEventListener('load', function () {
                        if (xhr.status !== 200) {
                            return;
                        }

                        var userId = null;

                        try {
                            var data = xhr.responseType === 'json' ? xhr.response : JSON.parse(xhr.responseText);

                            userId = (data && data.user && data.user.id) || null;
                        } catch (e) {}

                        auth.loggedIn = true;
                        auth.userId = userId;

                        window.dispatchEvent(new Event('mc-pwa:login'));
                    });
                }
            } catch (e) {}

            return openRequest.apply(this, arguments);
        };
    }

    if (!('serviceWorker' in navigator)) {
        return;
    }

    var BASE = window.location.pathname.replace(/[^/]*$/, '');

    var entryUrl = function (name) {
        return BASE + '?entryPoint=' + name;
    };

    // Storage can throw (private mode, blocked site data): fall back to memory.
    var LS = (function () {
        try {
            var storage = window.localStorage;

            storage.getItem('mcPwaProbe');

            return storage;
        } catch (e) {
            var memory = {};

            return {
                getItem: function (k) { return Object.prototype.hasOwnProperty.call(memory, k) ? memory[k] : null; },
                setItem: function (k, v) { memory[k] = String(v); },
                removeItem: function (k) { delete memory[k]; },
            };
        }
    })();

    var config = null;
    var pushDone = false;
    var subscribeInProgress = false;
    var retries = 0;

    // The server keeps the subscription. The client sends it again only when the browser
    // subscription or the user changed, or after this time, to refresh the server record.
    var SUBSCRIPTION_KEY = 'mcPwaSubscription';
    var RESEND_AFTER = 12 * 3600 * 1000;
    var MAX_RETRIES = 3;
    var RETRY_DELAY = 60000;

    var isStandalone = function () {
        return window.matchMedia('(display-mode: standalone)').matches ||
            window.navigator.standalone === true;
    };

    // On iPhone, Safari outside the installed app has no Notification API.
    var notificationsSupported = function () {
        return 'Notification' in window && 'PushManager' in window;
    };

    var postJson = function (path, data) {
        return fetch(BASE + 'api/v1/' + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(data),
        });
    };

    // ------------------------------------------------------------------
    // 1. Manifest + meta tags
    // ------------------------------------------------------------------

    var injectManifest = function () {
        if (document.querySelector('link[rel="manifest"]')) {
            return;
        }

        var link = document.createElement('link');
        link.rel = 'manifest';
        link.href = entryUrl('pwaManifest');
        document.head.appendChild(link);

        if (!document.querySelector('meta[name="theme-color"]')) {
            var meta = document.createElement('meta');
            meta.name = 'theme-color';
            meta.content = (config && config.themeColor) || '#337ab7';
            document.head.appendChild(meta);
        }

        if (!document.querySelector('link[rel="apple-touch-icon"]')) {
            var apple = document.createElement('link');
            apple.rel = 'apple-touch-icon';
            apple.href = entryUrl('pwaIcon') + '&size=192&maskable=1';
            document.head.appendChild(apple);
        }
    };

    // ------------------------------------------------------------------
    // 2. Service worker
    // ------------------------------------------------------------------

    var registerServiceWorker = function () {
        return navigator.serviceWorker
            .register(entryUrl('pwaServiceWorker'), {scope: BASE})
            .catch(function (e) {
                console.warn('MC PWA: SW registration failed', e);

                return null;
            });
    };

    // ------------------------------------------------------------------
    // 3. Push subscription
    // ------------------------------------------------------------------

    var urlBase64ToUint8Array = function (base64String) {
        var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        var rawData = window.atob(base64);
        var outputArray = new Uint8Array(rawData.length);

        for (var i = 0; i < rawData.length; i++) {
            outputArray[i] = rawData.charCodeAt(i);
        }

        return outputArray;
    };

    var getPlatform = function () {
        if (navigator.userAgentData && navigator.userAgentData.platform) {
            return navigator.userAgentData.platform;
        }

        var ua = navigator.userAgent;

        if (/iPhone|iPod/.test(ua)) {
            return 'iOS';
        }

        if (
            /iPad/.test(ua) ||
            (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
        ) {
            return 'iPadOS';
        }

        if (/Android/.test(ua)) {
            return 'Android';
        }

        if (/Windows/.test(ua)) {
            return 'Windows';
        }

        if (/Macintosh/.test(ua)) {
            return 'macOS';
        }

        if (/CrOS/.test(ua)) {
            return 'ChromeOS';
        }

        if (/Linux/.test(ua)) {
            return 'Linux';
        }

        return navigator.platform || 'unknown';
    };

    var sameKey = function (buffer, bytes) {
        if (!buffer) {
            return false;
        }

        var current = new Uint8Array(buffer);

        if (current.length !== bytes.length) {
            return false;
        }

        for (var i = 0; i < current.length; i++) {
            if (current[i] !== bytes[i]) {
                return false;
            }
        }

        return true;
    };

    var readSentSubscription = function () {
        try {
            return JSON.parse(LS.getItem(SUBSCRIPTION_KEY) || 'null');
        } catch (e) {
            return null;
        }
    };

    var isAlreadySent = function (subscription) {
        var sent = readSentSubscription();

        return !!(
            sent &&
            auth.userId &&
            sent.userId === auth.userId &&
            sent.endpoint === subscription.endpoint &&
            Date.now() - sent.at < RESEND_AFTER
        );
    };

    var rememberSent = function (subscription) {
        if (!auth.userId) {
            LS.removeItem(SUBSCRIPTION_KEY);

            return;
        }

        LS.setItem(SUBSCRIPTION_KEY, JSON.stringify({
            endpoint: subscription.endpoint,
            userId: auth.userId,
            at: Date.now(),
        }));
    };

    // A network error or a server error is tried again a few times; a refusal (4xx) is not.
    var retryLater = function (registration) {
        if (retries >= MAX_RETRIES) {
            return;
        }

        retries++;

        window.setTimeout(function () {
            subscribeToPush(registration);
        }, RETRY_DELAY);
    };

    var subscribeToPush = function (registration) {
        if (pushDone || subscribeInProgress) {
            return;
        }

        if (!config || !config.pushEnabled || !config.vapidPublicKey) {
            return;
        }

        if (config.subscriptionsEnabled === false) {
            return;
        }

        if (!notificationsSupported() || Notification.permission !== 'granted') {
            return;
        }

        subscribeInProgress = true;

        var serverKey = urlBase64ToUint8Array(config.vapidPublicKey);

        var subscribeAndSave = function (mayReplace) {
            return registration.pushManager
                .subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: serverKey,
                })
                .then(function (subscription) {
                    if (isAlreadySent(subscription)) {
                        pushDone = true;

                        return null;
                    }

                    return postJson('McPwa/subscription', {
                        action: 'subscribe',
                        subscription: subscription.toJSON(),
                        platform: getPlatform(),
                        userAgent: navigator.userAgent.substring(0, 250),
                    }).then(function (response) {
                        if (response.ok) {
                            rememberSent(subscription);
                        }

                        return response;
                    });
                })
                .then(function (response) {
                    if (!response) {
                        return;
                    }

                    if (response.ok) {
                        pushDone = true;

                        return;
                    }

                    // 409: the browser's subscription still belongs to the previous user of this
                    // device (their session ended without a logout). Drop it, so the device stops
                    // showing their notifications, and subscribe once more for the current user.
                    // Only one immediate retry; after that the 20-second timer takes over.
                    if (mayReplace && response.status === 409) {
                        return registration.pushManager.getSubscription()
                            .then(function (old) {
                                return old ? old.unsubscribe() : null;
                            })
                            .then(function () {
                                return subscribeAndSave(false);
                            });
                    }

                    console.warn('MC PWA: subscription rejected', response.status);

                    if (response.status >= 500) {
                        retryLater(registration);
                    }
                });
        };

        // A subscription made with another (rotated) VAPID key must be replaced,
        // otherwise the browser refuses to subscribe again.
        registration.pushManager.getSubscription()
            .then(function (existing) {
                if (existing && !sameKey(existing.options && existing.options.applicationServerKey, serverKey)) {
                    return existing.unsubscribe();
                }
            })
            .then(function () {
                return subscribeAndSave(true);
            })
            .catch(function (e) {
                console.warn('MC PWA: push subscription failed', e);

                retryLater(registration);
            })
            .finally(function () {
                subscribeInProgress = false;
            });
    };

    /**
     * Removes this device's push subscription (browser and server) so that
     * notifications of the logging-out user stop arriving on a shared device.
     */
    var unsubscribeOnLogout = function (registration) {
        pushDone = false;
        retries = 0;

        LS.removeItem(SUBSCRIPTION_KEY);

        registration.pushManager.getSubscription()
            .then(function (subscription) {
                if (!subscription) {
                    return;
                }

                var json = subscription.toJSON();

                return postJson('McPwa/subscription', {action: 'unsubscribe', subscription: json})
                    .then(function (response) {
                        if (response && !response.ok) {
                            console.warn('MC PWA: logout unsubscribe rejected', response.status);
                        }
                    })
                    .catch(function (e) {
                        console.warn('MC PWA: logout unsubscribe failed', e);
                    })
                    .then(function () {
                        return subscription.unsubscribe();
                    });
            })
            .catch(function (e) {
                console.warn('MC PWA: logout unsubscribe failed', e);
            });
    };

    var watchAuth = function (registration) {
        window.addEventListener('mc-pwa:logout', function () {
            unsubscribeOnLogout(registration);
        });

        window.addEventListener('mc-pwa:login', function () {
            subscribeToPush(registration);
        });

        // The permission can also be given later in the browser's site settings.
        if (navigator.permissions && navigator.permissions.query) {
            navigator.permissions.query({name: 'notifications'})
                .then(function (status) {
                    status.addEventListener('change', function () {
                        if (status.state === 'granted' && auth.loggedIn) {
                            subscribeToPush(registration);
                        }
                    });
                })
                .catch(function () {});
        }

        // Normally the login event comes from App/user. If this script saw no such request,
        // one late attempt keeps the subscription working (it fails while logged out).
        window.setTimeout(function () {
            if (!auth.loggedIn) {
                subscribeToPush(registration);
            }
        }, 30000);
    };

    var requestPermissionOnGesture = function (registration) {
        // Ask for the notification permission only inside the installed app
        // (standalone mode), on the first user gesture. Browsers require a
        // gesture; iOS enforces it strictly.
        if (!config || !config.pushEnabled || !notificationsSupported()) {
            return;
        }

        if (Notification.permission === 'granted') {
            if (auth.loggedIn) {
                subscribeToPush(registration);
            }

            return;
        }

        if (Notification.permission === 'denied' || !isStandalone()) {
            return;
        }

        var handler = function () {
            document.removeEventListener('click', handler);

            Notification.requestPermission().then(function (permission) {
                if (permission === 'granted') {
                    subscribeToPush(registration);
                }
            });
        };

        document.addEventListener('click', handler, {once: true});
    };

    // ------------------------------------------------------------------
    // 4. Anonymous statistics
    // ------------------------------------------------------------------

    var getAnonymousId = function () {
        var id = LS.getItem('mcPwaAnonymousId');

        if (!id) {
            if (window.crypto && window.crypto.randomUUID) {
                id = window.crypto.randomUUID();
            } else {
                id = 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, function () {
                    return Math.floor(Math.random() * 16).toString(16);
                });
            }

            LS.setItem('mcPwaAnonymousId', id);
        }

        return id;
    };

    var getDeviceType = function () {
        var ua = navigator.userAgent;

        if (/iPad|Android(?!.*Mobile)/i.test(ua)) {
            return 'tablet';
        }

        if (/Mobi|iPhone|Android/i.test(ua)) {
            return 'phone';
        }

        if (/Windows|Macintosh|Linux|CrOS/i.test(ua)) {
            return 'desktop';
        }

        return 'other';
    };

    /**
     * OS version from the user-agent string. Only patterns that are NOT
     * frozen by browsers are trusted:
     *  - iOS/iPadOS Safari reports the real version;
     *  - Firefox on Android reports the real version; Chrome's reduced UA
     *    is always "Android 10; K" and is skipped;
     *  - "Windows NT 10.0" and "Mac OS X 10_15_7" are frozen — skipped.
     * Returns '' when the version cannot be trusted.
     */
    var getOsVersionFromUa = function () {
        var ua = navigator.userAgent;

        var m = ua.match(/(?:iPhone|iPad|iPod).*?OS\s(\d+(?:[_.]\d+)*)/);

        if (m) {
            return m[1].replace(/_/g, '.');
        }

        m = ua.match(/Android\s(\d+(?:\.\d+)*)/);

        if (m && !/Android 10; K/.test(ua)) {
            return m[1];
        }

        return '';
    };

    /**
     * Resolves {platform, osVersion}. Prefers User-Agent Client Hints
     * (Chromium): platformVersion is the real OS version there.
     * On Windows the hint is a build-based number: major >= 13 means
     * Windows 11, 1..12 means Windows 10.
     */
    var getOsInfo = function () {
        var uad = navigator.userAgentData;

        var fallback = function () {
            return {
                platform: getPlatform(),
                osVersion: getOsVersionFromUa(),
            };
        };

        if (!uad || !uad.getHighEntropyValues) {
            return Promise.resolve(fallback());
        }

        return uad.getHighEntropyValues(['platformVersion'])
            .then(function (values) {
                var platform = uad.platform || 'unknown';
                var version = String(values.platformVersion || '');
                var major = parseInt(version.split('.')[0], 10);

                if (platform === 'Windows') {
                    if (isNaN(major)) {
                        version = '';
                    } else if (major >= 13) {
                        version = '11';
                    } else if (major > 0) {
                        version = '10';
                    } else {
                        version = '';
                    }
                } else {
                    version = version.replace(/(\.0)+$/, '');
                }

                return {platform: platform, osVersion: version};
            })
            .catch(fallback);
    };

    var sendStats = function () {
        if (!config || !config.statsEnabled) {
            return;
        }

        getOsInfo().then(function (os) {
            return postJson('McPwa/stats', {
                anonymousId: getAnonymousId(),
                platform: os.platform,
                osVersion: os.osVersion,
                deviceType: getDeviceType(),
                language: (navigator.language || '').substring(0, 10),
                userAgent: navigator.userAgent.substring(0, 250),
            });
        }).catch(function () {});
    };

    var sendStatsThrottled = function () {
        var last = parseInt(LS.getItem('mcPwaStatsSentAt') || '0', 10);

        if (Date.now() - last < 20 * 3600 * 1000) {
            return;
        }

        LS.setItem('mcPwaStatsSentAt', String(Date.now()));
        sendStats();
    };

    // ------------------------------------------------------------------
    // Bootstrap
    // ------------------------------------------------------------------

    var start = function () {
        fetch(entryUrl('pwaConfig'), {credentials: 'same-origin'})
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('config unavailable');
                }

                return response.json();
            })
            .then(function (data) {
                config = data;

                if (!config.enabled) {
                    return;
                }

                injectManifest();

                return registerServiceWorker().then(function (registration) {
                    if (!registration) {
                        return;
                    }

                    requestPermissionOnGesture(registration);
                    watchAuth(registration);

                    window.addEventListener('appinstalled', function () {
                        LS.removeItem('mcPwaStatsSentAt');
                        sendStatsThrottled();
                    });

                    if (isStandalone()) {
                        sendStatsThrottled();
                    }
                });
            })
            .catch(function (e) {
                console.warn('MC PWA: start failed.', e);
            });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
