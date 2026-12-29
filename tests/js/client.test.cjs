/**
 * Unit tests of the client scripts (engeen.js and its dialog drivers), run with `node --test tests/js`.
 * The scripts are classic browser scripts: they run here in a vm context with stubbed globals.
 */
'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const js = (file) => fs.readFileSync(path.join(__dirname, '../../resources/js', file), 'utf8');

/** A context that behaves like a page: the scripts run in it as classic scripts. */
function page(extra = {}) {
    const ctx = vm.createContext({ console: { log: () => {} }, ran: [], ...extra });
    vm.runInContext('globalThis.window = globalThis', ctx);
    return ctx;
}

/** A SweetAlert2 stand-in: records the options and closes with the given result. */
function swal(result) {
    const fired = [];
    const Swal = {
        DismissReason: { backdrop: 'backdrop', cancel: 'cancel', close: 'close', esc: 'esc', timer: 'timer' },
        fire: (options) => { fired.push(options); return Promise.resolve(result); },
        isVisible: () => false,
        getPopup: () => null,
        close: () => {},
    };
    return { Swal, fired };
}

const tick = () => new Promise((resolve) => setImmediate(resolve));

// --- re-execution (a document written again loads the scripts again) ---

for (const file of ['engeen.js', 'drivers/engeen-swal2-driver.js', 'drivers/engeen-notiflix-driver.js']) {
    test(`${file} can run twice in the same page`, () => {
        const ctx = page();
        vm.runInContext(js(file), ctx);
        assert.doesNotThrow(() => vm.runInContext(js(file), ctx));
    });
}

test('running engeen.js again keeps the registered driver', () => {
    const ctx = page();
    vm.runInContext(js('engeen.js'), ctx);
    vm.runInContext('Engeen.setDialogDriver({ dialog() {}, toast() {}, close() {}, loading() {} })', ctx);
    vm.runInContext(js('engeen.js'), ctx);
    assert.notEqual(vm.runInContext('Engeen._dialogDriver', ctx), null);
});

// --- echo ---

test('echo is a command', () => {
    const ctx = page();
    vm.runInContext(js('engeen.js'), ctx);
    assert.equal(vm.runInContext('Engeen.hasCommands({ echo: "<!DOCTYPE html><title>x</title>" })', ctx), true);
});

test('echo renders the document before the other commands', async () => {
    const ctx = page({ document: { getElementById: (id) => (id === 'box' ? { set innerHTML(v) { ctx.ran.push('html ' + v); } } : null) } });
    vm.runInContext(js('engeen.js'), ctx);
    vm.runInContext(`
        Engeen.renderDocument = async (html) => { ran.push('echo ' + html); };
        Engeen.console.warning = (text) => ran.push('warning ' + text);
    `, ctx);

    await vm.runInContext('Engeen.executeCommands({ echo: "<p>doc</p>", html: { box: "x" } })', ctx);
    await vm.runInContext('Engeen.executeCommands({ echo: "<p>only</p>" })', ctx);

    assert.deepEqual([...ctx.ran], ['echo <p>doc</p>', 'html x', 'echo <p>only</p>']);
});

// --- swal2 driver: dialogs with a timer ---

function driverWith(result) {
    const { Swal, fired } = swal(result);
    const ctx = page({ Swal });
    vm.runInContext(js('drivers/engeen-swal2-driver.js'), ctx);
    return { ctx, fired, dialog: (args) => vm.runInContext('EngeenSwal2Driver', ctx).dialog(args) };
}

test('a dialog with a timer and no buttons shows no Ok button', () => {
    const { dialog, fired } = driverWith({ isDismissed: true, dismiss: 'timer' });
    dialog({ type: 'success', title: 'Saved', timer: { time: 1000 } });
    assert.equal(fired[0].showConfirmButton, false);
});

test('a dialog without buttons nor timer keeps the Ok button', () => {
    const { dialog, fired } = driverWith({ isConfirmed: true });
    dialog({ type: 'info', title: 'Hi' });
    assert.equal(fired[0].showConfirmButton, true);
    assert.equal(fired[0].confirmButtonText, 'Ok');
});

for (const [name, result] of [
    ['the timer ends', { isDismissed: true, dismiss: 'timer' }],
    ['Escape closes it', { isDismissed: true, dismiss: 'esc' }],
    ['it is closed by code', { isDismissed: true, dismiss: undefined }],
]) {
    test(`the timer callback runs when ${name}`, async () => {
        const { ctx, dialog } = driverWith(result);
        dialog({ type: 'success', title: 'Logged in', timer: { time: 1000, callback: "ran.push('timer')" } });
        await tick();
        assert.deepEqual([...ctx.ran], ['timer']);
    });
}

test('a button without callback falls back to the timer callback', async () => {
    const { ctx, dialog } = driverWith({ isConfirmed: true });
    dialog({ type: 'success', buttons: { confirm: { text: 'Ok' } }, timer: { time: 1000, callback: "ran.push('timer')" } });
    await tick();
    assert.deepEqual([...ctx.ran], ['timer']);
});

test('a button callback runs instead of the timer callback', async () => {
    const { ctx, dialog } = driverWith({ isConfirmed: true });
    dialog({
        type: 'success',
        buttons: { confirm: { text: 'Continue', callback: "ran.push('confirm')" } },
        timer: { time: 1000, callback: "ran.push('timer')" },
    });
    await tick();
    assert.deepEqual([...ctx.ran], ['confirm']);
});

test('cancel with a callback runs only the cancel callback', async () => {
    const { ctx, dialog } = driverWith({ isDismissed: true, dismiss: 'cancel' });
    dialog({
        type: 'question',
        buttons: { cancel: { text: 'No', callback: "ran.push('cancel')" } },
        timer: { time: 1000, callback: "ran.push('timer')" },
    });
    await tick();
    assert.deepEqual([...ctx.ran], ['cancel']);
});

// --- assignValue: values are data, never code ---

/** A page with engeen.js loaded; console errors are collected in `errors`. */
function engeenPage() {
    const ctx = page({ errors: [], warnings: [] });
    vm.runInContext(js('engeen.js'), ctx);
    vm.runInContext(`
        Engeen.console.error = (...a) => errors.push(a.join(' '));
        Engeen.console.warning = (...a) => warnings.push(a.join(' '));
    `, ctx);
    return ctx;
}

/** Runs executeCommands in the page with the given response and optional allowed list. */
const execute = (ctx, response, allowed) => {
    ctx.response = response;
    ctx.allowed = allowed;
    return vm.runInContext('Engeen.executeCommands(response, allowed)', ctx);
};

test('assignValue sets a global to a string, a number, a boolean, null and an object', async () => {
    const ctx = engeenPage();
    await execute(ctx, { assignValue: { s: 'text', n: 42, b: false, z: null, o: { a: [1, 2] } } });
    assert.equal(ctx.s, 'text');
    assert.equal(ctx.n, 42);
    assert.equal(ctx.b, false);
    assert.equal(ctx.z, null);
    assert.deepEqual(JSON.parse(JSON.stringify(ctx.o)), { a: [1, 2] });
});

for (const [name, value] of [
    ['a quote that closes the string', "a'; globalThis.hit = true; //"],
    ['a backslash before the quote', "a\\'; globalThis.hit = true; //"],
    ['a line break', "line1\nglobalThis.hit = true;\nline3"],
    ['a closing script tag', '</script><script>globalThis.hit = true</script>'],
    ['a template literal', '${globalThis.hit = true}`'],
]) {
    test(`assignValue keeps ${name} as plain text`, async () => {
        const ctx = engeenPage();
        await execute(ctx, { assignValue: { v: value } });
        assert.equal(ctx.hit, undefined, 'the value ran as code');
        assert.equal(ctx.v, value);
    });
}

for (const name of ['x = 1; globalThis.hit = true; //', 'a b', '1abc', '', 'a..b', 'a.', "a['b']", '__proto__.polluted', 'a.constructor.prototype.p', 'a.__proto__.p']) {
    test(`assignValue refuses the variable name ${JSON.stringify(name)}`, async () => {
        const ctx = engeenPage();
        await execute(ctx, { assignValue: { [name]: 'x' } });
        assert.equal(ctx.hit, undefined);
        assert.equal(vm.runInContext('({}).polluted', ctx), undefined);
        assert.equal(ctx.errors.length, 1, 'it should report the refused name');
    });
}

test('assignValue sets a dotted path and creates the missing objects', async () => {
    const ctx = engeenPage();
    await execute(ctx, { assignValue: { 'app.config.theme': 'dark' } });
    assert.equal(ctx.app.config.theme, 'dark');
});

test('assignValue applies every assignment of the response', async () => {
    const ctx = engeenPage();
    await execute(ctx, { assignValue: { first: 1, second: 2 } });
    assert.equal(ctx.first, 1);
    assert.equal(ctx.second, 2);
});

// --- a list of allowed commands (push channels) ---

test('executeCommands without a list runs every command', async () => {
    const ctx = engeenPage();
    await execute(ctx, { script: "globalThis.ranScript = true", assignValue: { v: 1 } });
    assert.equal(ctx.ranScript, true);
    assert.equal(ctx.v, 1);
});

test('executeCommands with a list ignores the other commands and says so', async () => {
    const ctx = engeenPage();
    await execute(ctx, { script: "globalThis.ranScript = true", assignValue: { v: 1 }, echo: '<p>x</p>', includeScript: ['/x.js'], console_log: 'hi' }, ['log']);
    assert.equal(ctx.ranScript, undefined);
    assert.equal(ctx.v, undefined);
    assert.match(ctx.warnings[0], /^Commands not allowed here were ignored/);
    for (const name of ['script', 'assignValue', 'echo', 'includeScript']) assert.match(ctx.warnings[0], new RegExp(name));
});

test('executeCommands with a list still runs the listed commands', async () => {
    const box = { innerHTML: '' };
    const ctx = page({ errors: [], warnings: [], document: { getElementById: (id) => (id === 'box' ? box : null) } });
    vm.runInContext(js('engeen.js'), ctx);
    ctx.response = { html: { box: '<b>hi</b>' }, script: "globalThis.ranScript = true" };
    ctx.allowed = ['html'];
    await vm.runInContext('Engeen.executeCommands(response, allowed)', ctx);
    assert.equal(box.innerHTML, '<b>hi</b>');
    assert.equal(ctx.ranScript, undefined);
});

test('an empty list runs nothing', async () => {
    const ctx = engeenPage();
    await execute(ctx, { assignValue: { v: 1 } }, []);
    assert.equal(ctx.v, undefined);
});

// --- a push notice must not close the dialog the user works in (1.9.1) ---

test('executeCommands closes the open dialog only when told to', async () => {
    const box = { innerHTML: '' };
    const ctx = page({ closed: 0, document: { getElementById: () => box } });
    vm.runInContext(js('engeen.js'), ctx);
    vm.runInContext('Engeen.setDialogDriver({ dialog() {}, toast() {}, close() { closed++; }, loading() {} })', ctx);

    ctx.response = { html: { box: 'a' } };
    await vm.runInContext('Engeen.executeCommands(response, ["html"])', ctx);
    assert.equal(ctx.closed, 0);

    await vm.runInContext('Engeen.executeCommands(response, ["html"], true)', ctx);
    assert.equal(ctx.closed, 1);
});

// --- the tab id of seba1rx/tabmanager goes with every request ---

/** A page with a fetch stub that records the headers of each request. */
function fetchPage(extra = {}) {
    const ctx = page({ sent: [], URLSearchParams, ...extra });
    vm.runInContext(`
        globalThis.fetch = async (url, init) => {
            sent.push(init.headers);
            return { ok: true, status: 200, headers: { get: () => 'application/json' }, json: async () => ({}), text: async () => '{}' };
        };
    `, ctx);
    vm.runInContext(js('engeen.js'), ctx);
    vm.runInContext('Engeen.console.warning = () => {}', ctx);
    return ctx;
}

test('requests carry X-TabManager-TabId when TabManagerClient is on the page', async () => {
    const ctx = fetchPage();
    // tabmanager declares `const TabManagerClient` in its own classic script
    vm.runInContext("const TabManagerClient = { tab: { id: '6f1c2a9e-4b7d-4c1e-9a3f-1b2c3d4e5f60' } };", ctx);
    await vm.runInContext("Engeen.request.post({ url: '/x' })", ctx);
    await vm.runInContext("Engeen.request.get({ url: '/x' })", ctx);
    assert.equal(ctx.sent.length, 2);
    for (const headers of ctx.sent) assert.equal(headers['X-TabManager-TabId'], '6f1c2a9e-4b7d-4c1e-9a3f-1b2c3d4e5f60');
});

test('requests carry no tab header without tabmanager or with an id that is not valid', async () => {
    const ctx = fetchPage();
    await vm.runInContext("Engeen.request.post({ url: '/x' })", ctx);
    vm.runInContext("globalThis.TabManagerClient = { tab: { id: 'bad id\\r\\nX: y' } };", ctx);
    await vm.runInContext("Engeen.request.post({ url: '/x' })", ctx);
    for (const headers of ctx.sent) assert.equal('X-TabManager-TabId' in headers, false);
});

test('the tab header is not sent to another origin', async () => {
    const ctx = fetchPage({ URL, location: { href: 'https://app.example/page', origin: 'https://app.example' } });
    vm.runInContext("globalThis.TabManagerClient = { tab: { id: '6f1c2a9e-4b7d-4c1e-9a3f-1b2c3d4e5f60' } };", ctx);
    await vm.runInContext("Engeen.request.post({ url: '/same' })", ctx);
    await vm.runInContext("Engeen.request.post({ url: 'https://other.example/x' })", ctx);
    assert.equal(ctx.sent[0]['X-TabManager-TabId'], '6f1c2a9e-4b7d-4c1e-9a3f-1b2c3d4e5f60');
    assert.equal('X-TabManager-TabId' in ctx.sent[1], false);
});
