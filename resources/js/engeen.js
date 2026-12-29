/**
 * Engeen Client
 *
 * Zero external dependencies. Requires a dialog driver registered via
 * Engeen.setDialogDriver() before using dialog or toast functionality.
 *
 * Available drivers (include one after this script):
 *   + drivers/engeen-swal2-driver.js     (SweetAlert2 11.15+)
 *   + drivers/engeen-notiflix-driver.js  (Notiflix v3+)
 *
 * Requests are sent using the native fetch() API with the header
 * X-Requested-With: fetch, which the backend detects as RequestType::Fetch.
 *
 * Optional global: set DEBUG_FRONTEND = true to enable verbose console output.
 *
 * Running this script again (a document rendered by the echo command that includes it)
 * keeps the first Engeen, with its driver and state.
 */
var Engeen = globalThis.Engeen ?? {

    _dialogDriver: null,

    /**
     * Key fragments whose values are masked in debug output (DEBUG_FRONTEND).
     * Add your own: Engeen.redactKeys.push('rut');
     * @type {string[]}
     */
    redactKeys: ['password', 'clave', 'secret', 'token', 'authorization', 'api_key', 'apikey', 'cookie', 'cvv', 'card'],

    /**
     * Returns a copy of a value with sensitive keys masked, for debug output only.
     * @param {*} value
     * @returns {*}
     */
    redact: (value) => {
        if (Array.isArray(value)) return value.map(Engeen.redact);
        if (value === null || typeof value !== 'object') return value;
        const out = {};
        for (const [key, item] of Object.entries(value)) {
            const k = key.toLowerCase();
            out[key] = Engeen.redactKeys.some((part) => k.includes(part)) ? '[REDACTED]' : Engeen.redact(item);
        }
        return out;
    },

    /**
     * The CSRF token: set with Engeen.setCsrfToken() or read from <meta name="csrf-token">.
     * @returns {string|null}
     */
    csrfToken: () => Engeen._csrfToken
        ?? (typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') : null)
        ?? null,

    /** @type {string|null} */
    _csrfToken: null,

    /**
     * The header that tells the server which browser tab sends the request (seba1rx/tabmanager).
     *
     * Without it the server falls back to tabmanager's cookie, which every tab of the browser
     * shares, so per-tab session data would mix. Empty when TabManagerClient is not on the
     * page or has not assigned the tab id yet, and for a URL of another origin (the id is no
     * business of another site, and the header would need CORS there).
     *
     * @param {string|null} [url] the request URL; null skips the origin check
     * @returns {Object<string, string>}
     */
    tabHeaders: (url = null) => {
        const client = typeof TabManagerClient !== 'undefined' ? TabManagerClient : globalThis.TabManagerClient;
        const id = client?.tab?.id;
        if (typeof id !== 'string' || !/^[A-Za-z0-9-]{8,64}$/.test(id)) return {};
        if (url !== null && typeof location !== 'undefined') {
            try {
                if (new URL(url, location.href).origin !== location.origin) return {};
            } catch (e) {
                return {};
            }
        }
        return { 'X-TabManager-TabId': id };
    },

    /**
     * Sets the CSRF token explicitly (e.g. after the server rotates it).
     * @param {string|null} token
     */
    setCsrfToken: (token) => {
        Engeen._csrfToken = token;
    },

    /**
     * Register a dialog/toast driver.
     * @param {Object} driver - must implement: dialog(), toast(), close(), loading()
     */
    setDialogDriver: (driver) => {
        Engeen._dialogDriver = driver;
    },

    form: {
        /**
         * Serialize a form's values into a plain object.
         * @param {string} form_id
         * @returns {Object}
         */
        getData: (form_id) => {
            const form = document.getElementById(form_id);
            const data = {};
            new FormData(form).forEach((value, key) => { data[key] = value; });
            return data;
        },
    },

    /**
     * Navigate to a route or URL.
     * @param {string} path
     */
    route: (path) => {
        try {
            window.location.replace(path);
        } catch (e) {
            Engeen.console.error(e.message, e.stack);
        }
    },

    /**
     * Alias for Engeen.route.
     * @param {string} url
     */
    redirect: (url) => {
        try {
            window.location.replace(url);
        } catch (e) {
            Engeen.console.error(e.message, e.stack);
        }
    },

    request: {
        /** @param {Object} arg */
        post:   (arg) => Engeen.request.send(arg, 'POST'),
        /** @param {Object} arg */
        get:    (arg) => Engeen.request.send(arg, 'GET'),
        /** @param {Object} arg */
        put:    (arg) => Engeen.request.send(arg, 'PUT'),
        /** @param {Object} arg */
        delete: (arg) => Engeen.request.send(arg, 'DELETE'),

        /**
         * Send a request to the server and process the command response.
         *
         * @param {Object} arg
         * @param {string}  arg.url           - target route
         * @param {Object}  [arg.payload]     - data to send
         * @param {string|boolean} [arg.showLoading] - show loading dialog; pass true or a custom title string
         * @param {string}  [arg.before_script] - JS evaluated before the request is sent
         * @param {string}  [arg.done_script]   - JS evaluated after the response is received
         * @param {string}  method
         * @returns {Promise<void>}
         */
        send: async (arg, method = 'POST') => {
            const d = Boolean(typeof DEBUG_FRONTEND !== 'undefined' ? DEBUG_FRONTEND : false);

            if (d) Engeen.console.debug(`sending ${method}`, Engeen.redact(arg.payload));

            // Whether THIS call opened the loading dialog, so only it may close it afterwards (see
            // executeCommands' closeOwnLoadingDialog parameter).
            const ownsLoadingDialog = typeof arg.showLoading !== 'undefined';
            if (ownsLoadingDialog) {
                const title = (arg.showLoading === '' || arg.showLoading === null || arg.showLoading === true)
                    ? 'Processing request'
                    : arg.showLoading;
                Engeen._dialogDriver?.loading(title);
            }

            if (typeof arg.before_script !== 'undefined') {
                if (d) Engeen.console.debug('eval before_script');
                try { eval(arg.before_script); } catch (e) { Engeen.console.error(e.message, e.stack); }
            }

            const headers = { 'X-Requested-With': 'fetch', ...Engeen.tabHeaders(arg.url ?? '/') };
            if (method !== 'GET') {
                const csrf = Engeen.csrfToken();
                if (csrf) headers['X-CSRF-Token'] = csrf;
            }
            let url  = arg.url ?? '/';
            let body;

            if (method === 'GET') {
                const qs = new URLSearchParams(arg.payload ?? {}).toString();
                if (qs) url += (url.includes('?') ? '&' : '?') + qs;
            } else {
                headers['Content-Type'] = 'application/json';
                body = JSON.stringify(arg.payload ?? {});
            }

            let res = null;
            try {
                res = await fetch(url, { method, headers, body });
            } catch (e) {
                Engeen.console.error('Request failed', e.message);
                Engeen.request.onError(0, null);
            }

            if (res !== null) {
                // error pages (HTML/text) and empty bodies are not JSON
                let data = null;
                try { data = await res.json(); } catch { data = null; }
                if (d) Engeen.console.debug(`response received (${res.status})`, Engeen.redact(data));

                // 4xx/5xx answers of the framework carry commands (log + dialog): run them
                if (Engeen.hasCommands(data)) {
                    await Engeen.executeCommands(data, null, ownsLoadingDialog);
                } else if (!res.ok || data === null) {
                    Engeen.request.onError(res.status, data);
                } else {
                    await Engeen.executeCommands(data, null, ownsLoadingDialog);
                }
            }

            if (typeof arg.done_script !== 'undefined') {
                if (d) Engeen.console.debug('eval done_script');
                try { eval(arg.done_script); } catch (e) { Engeen.console.error(e.message, e.stack); }
            }
        },

        /**
         * Called when a request fails without commands to run: network error
         * (status 0), a non-JSON answer, or a 4xx/5xx without commands.
         * Override it to customize: Engeen.request.onError = (status, data) => { ... };
         *
         * @param {number} status HTTP status, 0 for network errors
         * @param {Object|null} data decoded JSON body, null when not JSON
         */
        onError: (status, data) => {
            const text = data?.error ?? 'The request could not be completed';
            // a 2xx only lands here when its body is not JSON: "Error 200" would read as nonsense
            const title = status === 0 ? 'Network error'
                : (status >= 200 && status < 300 ? 'Unexpected response' : `Error ${status}`);
            if (!Engeen._dialogDriver) {
                Engeen.console.error(title, text);
                Engeen.terminateDialog();
                return;
            }
            Engeen._dialogDriver.dialog({ type: 'error', title: title, text: text });
        },
    },

    /**
     * Tells whether a response body holds at least one Engeen command.
     * @param {*} obj decoded JSON body
     * @returns {boolean}
     */
    hasCommands: (obj) => {
        if (obj === null || typeof obj !== 'object' || Array.isArray(obj)) return false;
        return Engeen.commandNames.some((key) => typeof obj[key] !== 'undefined');
    },

    /**
     * Every key of a response that is a command.
     * @type {string[]}
     */
    commandNames: ['echo', 'html', 'script', 'console_log', 'log', 'dialog', 'toast', 'assignValue', 'includeScript', 'includeCss'],

    /**
     * URLs of the scripts/stylesheets already added by includeScript/includeCss
     * @type {Set<string>}
     */
    _loadedAssets: new Set(),

    /**
     * Load the includeCss and includeScript assets of a response.
     *
     * Stylesheets are appended to <head>; scripts are appended to <body> one
     * after the other, each waiting for the previous to load, so a script can
     * depend on the one before it. Assets already on the page are skipped.
     * A file that fails to load is logged and does not stop the rest.
     *
     * @param {Object} response
     * @returns {Promise<void>} resolves once every asset loaded or failed
     */
    loadAssets: async (response) => {
        const d = Boolean(typeof DEBUG_FRONTEND !== 'undefined' ? DEBUG_FRONTEND : false);
        const onPage = (tag, attr, url) => Array.from(document.getElementsByTagName(tag))
            .some((el) => el.getAttribute(attr) === url);
        const load = (el, url) => new Promise((resolve) => {
            el.onload = () => resolve();
            el.onerror = () => {
                // the next attempt for this URL should try again
                Engeen._loadedAssets.delete(url);
                Engeen.console.error('Could not load asset', url);
                resolve();
            };
        });

        for (const url of Array.isArray(response.includeCss) ? response.includeCss : []) {
            if (Engeen._loadedAssets.has(url) || onPage('link', 'href', url)) continue;
            Engeen._loadedAssets.add(url);
            if (d) Engeen.console.debug('includeCss', url);
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = url;
            const loaded = load(link, url);
            document.head.appendChild(link);
            await loaded;
        }

        for (const url of Array.isArray(response.includeScript) ? response.includeScript : []) {
            if (Engeen._loadedAssets.has(url) || onPage('script', 'src', url)) continue;
            Engeen._loadedAssets.add(url);
            if (d) Engeen.console.debug('includeScript', url);
            const script = document.createElement('script');
            script.src = url;
            // dynamic scripts are async by default; keep them in the declared order
            script.async = false;
            const loaded = load(script, url);
            document.body.appendChild(script);
            await loaded;
        }
    },

    /**
     * Assign a value to a global variable named by a dotted path (`config.theme`), creating the missing objects.
     * The name must be plain identifiers separated by dots; `__proto__`, `constructor` and `prototype` are refused.
     *
     * @param {string} path
     * @param {*} value
     * @returns {void}
     * @throws {Error} when the name is not allowed
     */
    assignGlobal: (path, value) => {
        const names = String(path).split('.');
        const forbidden = ['__proto__', 'constructor', 'prototype'];
        if (!names.every((n) => /^[A-Za-z_$][A-Za-z0-9_$]*$/.test(n) && !forbidden.includes(n))) {
            throw new Error(`variable name not allowed: ${JSON.stringify(path)}`);
        }
        let target = globalThis;
        for (const name of names.slice(0, -1)) {
            if (target[name] === null || typeof target[name] !== 'object') target[name] = {};
            target = target[name];
        }
        target[names[names.length - 1]] = value;
    },

    /**
     * Process the command object received from the server.
     * includeCss/includeScript assets are loaded first, so the html and
     * script commands of the same response can use them.
     *
     * With `allowed`, only those commands run and the others are dropped with a warning. Without it, every
     * command runs. Use it for anything that is not the answer to your own request, such as a push channel.
     *
     * The list filters command names only, it does not make their content safe: `html` assigns innerHTML and
     * the dialog drivers render `toast`/`dialog` texts as HTML, so an `onerror` attribute in them runs code.
     * Allow those only for messages your own server builds, with every user value escaped.
     *
     * @param {Object} response
     * @param {string[]|null} [allowed] names of the commands that may run; null for all
     * @param {boolean} [closeOwnLoadingDialog] close the loading dialog when this response carries none
     *     of its own. Pass true only from the request that itself opened that loading dialog
     *     (`Engeen.request.send` does, when called with `showLoading`): the dialog driver shows a single
     *     dialog at a time, so closing it unconditionally here would also dismiss a dialog that a
     *     concurrent, unrelated request opened and is still showing.
     * @returns {Promise<void>} resolves when every command ran
     */
    executeCommands: async (response, allowed = null, closeOwnLoadingDialog = false) => {
        if (Array.isArray(allowed)) {
            const dropped = Engeen.commandNames.filter((key) => typeof response[key] !== 'undefined' && !allowed.includes(key));
            if (dropped.length > 0) Engeen.console.warning(`Commands not allowed here were ignored: ${dropped.join(', ')}`);
            response = Object.fromEntries(Object.entries(response).filter(([key]) => !dropped.includes(key)));
        }
        const d = Boolean(typeof DEBUG_FRONTEND !== 'undefined' ? DEBUG_FRONTEND : false);
        if (d) Engeen.console.debug('handling response', Engeen.redact(response));

        let commands = 0;

        // echo — a whole HTML document (Commands::echo()) replaces the page; the other
        // commands of the response then apply to it
        if (typeof response.echo === 'string') {
            commands++;
            if (d) Engeen.console.debug('echo → document');
            Engeen.terminateDialog();   // the dialog lives in the body that is replaced
            await Engeen.renderDocument(response.echo);
        }

        if (Array.isArray(response.includeCss) || Array.isArray(response.includeScript)) {
            commands++;
            await Engeen.loadAssets(response);
        }

        // html — assign innerHTML to elements by id
        if (typeof response.html !== 'undefined') {
            commands++;
            Object.entries(response.html).forEach(([node_id, content]) => {
                if (d) Engeen.console.debug('html → #' + node_id, content);
                const el = document.getElementById(node_id);
                if (el) {
                    el.innerHTML = content;
                } else {
                    Engeen.console.warning(`html command: element #${node_id} not found in DOM`);
                }
            });
        }

        // script — eval arbitrary JS
        if (typeof response.script !== 'undefined') {
            commands++;
            try {
                if (d) Engeen.console.debug('eval response.script', response.script);
                eval(response.script);
            } catch (e) {
                Engeen.console.error('Error executing script command', e.message);
            }
        }

        // console_log — native console.log
        if (typeof response.console_log !== 'undefined') {
            commands++;
            console.log(response.console_log);
        }

        // log — typed colored console output
        if (typeof response.log !== 'undefined') {
            for (const [logType, entry] of Object.entries(response.log)) {
                commands++;
                try {
                    const fn = Engeen.console[logType];
                    if (typeof fn === 'function') {
                        typeof entry.details !== 'undefined'
                            ? fn(entry.text, entry.details)
                            : fn(entry.text);
                    }
                } catch (e) {
                    Engeen.console.error(`Error processing log (${logType})`, e.message);
                }
            }
        }

        // dialog — delegate to driver
        if (typeof response.dialog !== 'undefined') {
            if (!Engeen._dialogDriver) {
                Engeen.console.warning('dialog command received but no driver is registered — call Engeen.setDialogDriver()');
            } else {
                for (const [dialogType, conf] of Object.entries(response.dialog)) {
                    commands++;
                    try {
                        Engeen._dialogDriver.dialog({
                            type:    dialogType,
                            title:   conf.title,
                            text:    conf.text,
                            html:    conf.html,
                            buttons: conf.buttons,
                            timer:   conf.timer,
                        });
                    } catch (e) {
                        Engeen.console.error(`Error processing dialog (${dialogType})`, e.message);
                    }
                }
            }
        }

        // toast — delegate to driver
        if (typeof response.toast !== 'undefined') {
            if (!Engeen._dialogDriver) {
                Engeen.console.warning('toast command received but no driver is registered — call Engeen.setDialogDriver()');
            } else {
                for (const [toastType, conf] of Object.entries(response.toast)) {
                    commands++;
                    try {
                        Engeen._dialogDriver.toast({
                            type:     toastType,
                            title:    conf.title,
                            duration: conf.duration ?? 3000,
                            position: conf.position ?? 'top-end',
                        });
                    } catch (e) {
                        Engeen.console.error(`Error processing toast (${toastType})`, e.message);
                    }
                }
            }
        }

        // assignValue — assign global variables; the value is data, it never runs as code
        if (typeof response.assignValue !== 'undefined') {
            if (d) Engeen.console.debug('assignValue');
            commands++;
            for (const [varName, varValue] of Object.entries(response.assignValue)) {
                try {
                    Engeen.assignGlobal(varName, varValue);
                } catch (e) {
                    Engeen.console.error('Error processing assignValue', e.message);
                }
            }
        }

        if (commands === 0) Engeen.console.warning('No response commands were processed');

        if (closeOwnLoadingDialog) Engeen.terminateDialog(response);
    },

    /**
     * Replace the page with a full HTML document and run its scripts (the echo command).
     *
     * The head gets the document's metas (CSRF token), title and stylesheets; the page's own
     * <style> elements stay (libraries such as SweetAlert2 inject theirs there), those of an
     * earlier echo are replaced. Then the
     * body is replaced and the document's scripts run in order, head first, each external
     * one waiting for the previous to load. Scripts already on the page are not loaded again.
     *
     * @param {string} html a whole HTML document
     * @returns {Promise<void>} resolves when the scripts ran
     */
    renderDocument: async (html) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const loaded = new Set([...document.scripts].map((s) => s.src).filter(Boolean));

        Engeen._copyAttributes(doc.documentElement, document.documentElement, ['style']);
        Engeen._copyAttributes(doc.body, document.body);

        const headScripts = [...doc.head.querySelectorAll('script')];
        headScripts.forEach((s) => s.remove());
        // stylesheets added by includeCss go too: forget them, so a later includeCss loads them again
        // (_loadedAssets keeps the URL as includeCss gave it: relative or absolute)
        document.head.querySelectorAll('link[href]').forEach((link) => {
            Engeen._loadedAssets.delete(link.getAttribute('href'));
            Engeen._loadedAssets.delete(link.href);
        });
        // the <style> of an earlier echo go as well (not those injected by libraries)
        document.head.querySelectorAll('meta, title, link, base, style[data-engeen-echo]').forEach((n) => n.remove());
        document.head.append(...[...doc.head.childNodes].map((n) => {
            const node = document.importNode(n, true);
            if (node.nodeName === 'STYLE') node.setAttribute('data-engeen-echo', '');
            return node;
        }));
        document.title = doc.title;

        const bodyScripts = [...doc.body.querySelectorAll('script')];
        bodyScripts.forEach((s) => s.remove());
        document.body.replaceChildren(...[...doc.body.childNodes].map((n) => document.importNode(n, true)));

        for (const script of [...headScripts, ...bodyScripts]) {
            const src = script.getAttribute('src');
            if (src !== null) {
                const url = new URL(src, location.href).href;
                // includeScript scripts were in the replaced body: _loadedAssets remembers them
                if (loaded.has(url) || Engeen._loadedAssets.has(url) || Engeen._loadedAssets.has(src)) continue;
            }
            await Engeen._runScript(script, src !== null ? document.head : document.body);
        }
    },

    /**
     * Run a parsed <script> (a parsed or imported script never runs on its own).
     * @param {HTMLScriptElement} source
     * @param {HTMLElement} parent where the new script element goes
     * @returns {Promise<void>} resolves when it ran (or failed to load)
     */
    _runScript: (source, parent) => new Promise((resolve) => {
        const script = document.createElement('script');
        [...source.attributes].forEach((a) => script.setAttribute(a.name, a.value));
        if (source.hasAttribute('src')) {
            script.onload = () => resolve();
            script.onerror = () => { Engeen.console.error('Could not load ' + script.src); resolve(); };
            parent.append(script);
        } else {
            script.textContent = source.textContent;
            parent.append(script);   // inline: runs on insertion
            resolve();
        }
    }),

    /**
     * Copy the attributes of an element over another one's.
     * @param {Element} from
     * @param {Element} to
     * @param {string[]} keep attributes of `to` that stay
     */
    _copyAttributes: (from, to, keep = []) => {
        [...to.attributes].filter((a) => !keep.includes(a.name)).forEach((a) => to.removeAttribute(a.name));
        [...from.attributes].forEach((a) => to.setAttribute(a.name, a.value));
    },

    /**
     * Close any open loading dialog if the response does not include a dialog command.
     * @param {Object|null} response
     */
    terminateDialog: (response = null) => {
        if (!Engeen._dialogDriver) return;
        if (response === null || typeof response.dialog === 'undefined') {
            Engeen._dialogDriver.close();
        }
    },

    // Backward-compatible wrappers — delegate to the registered driver
    popDialog: {
        info:     (args) => Engeen._dialogDriver?.dialog({ type: 'info',     ...args }),
        success:  (args) => Engeen._dialogDriver?.dialog({ type: 'success',  ...args }),
        warning:  (args) => Engeen._dialogDriver?.dialog({ type: 'warning',  ...args }),
        error:    (args) => Engeen._dialogDriver?.dialog({ type: 'error',    ...args }),
        question: (args) => Engeen._dialogDriver?.dialog({ type: 'question', ...args }),
        any: (args) => args?.loading
            ? Engeen._dialogDriver?.loading(args.title)
            : Engeen._dialogDriver?.dialog(args),
    },
    popToast: {
        info:     (args) => Engeen._dialogDriver?.toast({ type: 'info',     ...args }),
        success:  (args) => Engeen._dialogDriver?.toast({ type: 'success',  ...args }),
        warning:  (args) => Engeen._dialogDriver?.toast({ type: 'warning',  ...args }),
        error:    (args) => Engeen._dialogDriver?.toast({ type: 'error',    ...args }),
        question: (args) => Engeen._dialogDriver?.toast({ type: 'question', ...args }),
        any:      (args) => Engeen._dialogDriver?.toast(args),
    },

    colors: {
        white:   '#FFFFFF', black:   '#000000', blue:    '#0000FF',
        green:   '#008000', yellow:  '#FFFF00', red:     '#FF0000',
        orange:  '#FFA500', pink:    '#FFC0CB', purple:  '#800080',
        grey:    '#808080', gold:    '#FFD700', lime:    '#00FF00',
        aqua:    '#00FFFF', beige:   '#F5F5DC', crimson: '#DC143C',
        fuchsia: '#FF00FF',
    },

    console: {
        info: (text, obj) => {
            const style = `background:${Engeen.colors.aqua};color:${Engeen.colors.black}`;
            obj !== undefined
                ? console.log(`%c INFO %c ${text}`, style, '', obj)
                : console.log(`%c INFO %c ${text}`, style, '');
        },
        error: (text, obj) => {
            const style = `background:${Engeen.colors.red};color:${Engeen.colors.white}`;
            obj !== undefined
                ? console.log(`%c ERROR %c ${text}`, style, '', obj)
                : console.log(`%c ERROR %c ${text}`, style, '');
        },
        debug: (text, obj) => {
            const style = `background:${Engeen.colors.gold};color:${Engeen.colors.black}`;
            obj !== undefined
                ? console.log(`%c DEBUG %c ${text}`, style, '', obj)
                : console.log(`%c DEBUG %c ${text}`, style, '');
        },
        warning: (text, obj) => {
            const style = `background:${Engeen.colors.orange};color:${Engeen.colors.black}`;
            obj !== undefined
                ? console.log(`%c WARNING %c ${text}`, style, '', obj)
                : console.log(`%c WARNING %c ${text}`, style, '');
        },
    },

    tab: {
        id: null,
        generateUuid: () => {
            return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
                const r = Math.random() * 16 | 0;
                const v = c === 'x' ? r : ((r & 0x3) | 0x8);
                return v.toString(16);
            });
        },
        assignTabUuid: () => {
            let uid = window.sessionStorage.getItem('unique-tab-id');
            if (!uid || !window.name) {
                uid = Engeen.tab.generateUuid();
                window.sessionStorage.setItem('unique-tab-id', uid);
            }
            window.name   = uid;
            Engeen.tab.id = uid;
        },
    },
};
