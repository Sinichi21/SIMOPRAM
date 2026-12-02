import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import test from 'node:test';

test('hybrid falls back on disconnect, resynchronizes on reconnect and stops on teardown', async (context) => {
    context.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    globalThis.window = new EventTarget();
    globalThis.document = Object.assign(new EventTarget(), { hidden: false });
    Object.defineProperty(globalThis.navigator, 'onLine', { value: true, configurable: true });
    const { createInbox } = await import('../../resources/js/notification-inbox.js');
    const subscription = Object.assign(new EventEmitter(), { subscribed: false });
    const connection = new EventEmitter();
    for (const emitter of [subscription, connection]) {
        emitter.bind = emitter.on;
        emitter.unbind = emitter.off;
    }
    const channel = { subscription, listen() {}, stopListening() {} };
    const echo = { connector: { pusher: { connection } }, private: () => channel };
    const refreshInbox = context.mock.fn(async () => {});
    const inbox = createInbox({ refreshInbox }, 1, 'hybrid', 30, async () => echo);
    await inbox.init();

    subscription.emit('pusher:subscription_succeeded');
    context.mock.timers.tick(200);
    await Promise.resolve();
    context.mock.timers.tick(30_000);
    assert.equal(refreshInbox.mock.callCount(), 1);

    connection.emit('state_change', { current: 'unavailable' });
    context.mock.timers.tick(30_000);
    context.mock.timers.tick(200);
    await Promise.resolve();
    assert.equal(refreshInbox.mock.callCount(), 2);

    subscription.emit('pusher:subscription_succeeded');
    context.mock.timers.tick(200);
    await Promise.resolve();
    assert.equal(refreshInbox.mock.callCount(), 3);

    inbox.destroy();
    connection.emit('state_change', { current: 'unavailable' });
    context.mock.timers.tick(60_000);
    assert.equal(refreshInbox.mock.callCount(), 3);
});
