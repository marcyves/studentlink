import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
    POLL_INTERVAL_MS,
    isNearBottom,
    latestMessageId,
    mergeMessages,
    planArrival,
} from '../../resources/js/lib/chatRefresh.js';

const viewer = { id: 1, name: 'Alice' };
const other = { id: 2, name: 'Bob' };

function message(id, user, body = `m${id}`) {
    return { id, body, user };
}

describe('mergeMessages', () => {
    it('appends unseen messages in id order and ignores duplicates', () => {
        const current = [message(1, viewer), message(3, other)];
        const { messages, fresh } = mergeMessages(current, [
            message(3, other),
            message(2, viewer, 'entre'),
            message(4, other, 'après'),
        ]);

        assert.deepEqual(
            messages.map((item) => item.id),
            [1, 2, 3, 4],
        );
        assert.deepEqual(
            fresh.map((item) => item.body),
            ['entre', 'après'],
        );
        assert.notEqual(messages, current);
    });

    it('keeps the same array when the poll has nothing new', () => {
        const current = [message(1, viewer)];
        const merged = mergeMessages(current, [message(1, viewer)]);

        assert.equal(merged.messages, current);
        assert.deepEqual(merged.fresh, []);
    });
});

describe('planArrival', () => {
    it('does not alert or jump for the viewer’s own just-sent message', () => {
        const plan = planArrival({
            fresh: [message(8, viewer, 'le mien')],
            viewerId: viewer.id,
            ownSend: true,
            atBottom: false,
            tabHidden: false,
        });

        assert.equal(plan.scroll, true);
        assert.equal(plan.bannerIncrement, 0);
        assert.equal(plan.titleIncrement, 0);
        assert.deepEqual(plan.highlightIds, []);
    });

    it('follows quietly when a new message arrives at the bottom of a focused tab', () => {
        const plan = planArrival({
            fresh: [message(9, other)],
            viewerId: viewer.id,
            atBottom: true,
            tabHidden: false,
        });

        assert.equal(plan.scroll, true);
        assert.equal(plan.bannerIncrement, 0);
        assert.equal(plan.titleIncrement, 0);
        assert.deepEqual(plan.highlightIds, [9]);
    });

    it('keeps the scroll position and counts a banner when the reader is up in the history', () => {
        const plan = planArrival({
            fresh: [message(4, other), message(5, other)],
            viewerId: viewer.id,
            atBottom: false,
            tabHidden: false,
        });

        assert.equal(plan.scroll, false);
        assert.equal(plan.bannerIncrement, 2);
        assert.equal(plan.titleIncrement, 0);
        assert.deepEqual(plan.highlightIds, []);
    });

    it('changes the document title when the tab is in the background', () => {
        const atBottom = planArrival({
            fresh: [message(6, other)],
            viewerId: viewer.id,
            atBottom: true,
            tabHidden: true,
        });
        const readingHistory = planArrival({
            fresh: [message(7, other), message(8, viewer)],
            viewerId: viewer.id,
            atBottom: false,
            tabHidden: true,
        });

        assert.equal(atBottom.scroll, true);
        assert.equal(atBottom.bannerIncrement, 0);
        assert.equal(atBottom.titleIncrement, 1);
        assert.equal(readingHistory.scroll, false);
        assert.equal(readingHistory.bannerIncrement, 1);
        assert.equal(readingHistory.titleIncrement, 1);
    });

    it('does not treat another of the viewer’s own messages as an incoming alert', () => {
        const plan = planArrival({
            fresh: [message(10, viewer)],
            viewerId: viewer.id,
            ownSend: false,
            atBottom: false,
            tabHidden: true,
        });

        assert.equal(plan.scroll, false);
        assert.equal(plan.bannerIncrement, 0);
        assert.equal(plan.titleIncrement, 0);
    });
});

describe('poll helpers', () => {
    it('stays on a light interval and reports the latest id', () => {
        assert.equal(POLL_INTERVAL_MS, 5000);
        assert.equal(latestMessageId([]), 0);
        assert.equal(latestMessageId([message(4, viewer), message(9, other)]), 9);
    });

    it('treats a reader within a short distance of the end as being at the bottom', () => {
        const element = { scrollHeight: 400, scrollTop: 300, clientHeight: 80 };

        assert.equal(isNearBottom(element), true);
        assert.equal(isNearBottom({ scrollHeight: 800, scrollTop: 100, clientHeight: 80 }), false);
        assert.equal(isNearBottom(null), true);
    });
});
