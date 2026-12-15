export const POLL_INTERVAL_MS = 5000;
export const NEAR_BOTTOM_PX = 64;

export function latestMessageId(messages) {
    return messages.reduce((max, message) => Math.max(max, Number(message?.id) || 0), 0);
}

export function isNearBottom(element, threshold = NEAR_BOTTOM_PX) {
    if (!element) {
        return true;
    }

    return element.scrollHeight - element.scrollTop - element.clientHeight <= threshold;
}

/**
 * Append messages the thread does not already show, in id order.
 * The returned `messages` array is the previous one when nothing is new,
 * so a poll can refresh without rerendering the composer.
 */
export function mergeMessages(current, incoming) {
    const known = new Set(current.map((message) => message.id));
    const fresh = [];

    for (const message of incoming ?? []) {
        if (message?.id == null || known.has(message.id)) {
            continue;
        }

        known.add(message.id);
        fresh.push(message);
    }

    if (fresh.length === 0) {
        return { messages: current, fresh };
    }

    return {
        messages: [...current, ...fresh].sort((a, b) => a.id - b.id),
        fresh,
    };
}

/**
 * Decide how an open chat should react to messages it did not already show.
 * The viewer's own send is never an incoming alert. A focused reader already
 * at the bottom only gets a discreet highlight. Scrolling up keeps their place
 * and raises a banner. A background tab changes the document title.
 */
export function planArrival({ fresh, viewerId, ownSend = false, atBottom = true, tabHidden = false }) {
    const incoming = fresh.filter((message) => message.user?.id !== viewerId);
    const includesOwn = fresh.some((message) => message.user?.id === viewerId);

    if (ownSend) {
        return {
            scroll: true,
            bannerIncrement: 0,
            titleIncrement: tabHidden ? incoming.length : 0,
            highlightIds: [],
        };
    }

    if (incoming.length === 0) {
        return {
            scroll: includesOwn && atBottom,
            bannerIncrement: 0,
            titleIncrement: 0,
            highlightIds: [],
        };
    }

    if (!atBottom) {
        return {
            scroll: false,
            bannerIncrement: incoming.length,
            titleIncrement: tabHidden ? incoming.length : 0,
            highlightIds: [],
        };
    }

    if (tabHidden) {
        return {
            scroll: true,
            bannerIncrement: 0,
            titleIncrement: incoming.length,
            highlightIds: [],
        };
    }

    return {
        scroll: true,
        bannerIncrement: 0,
        titleIncrement: 0,
        highlightIds: incoming.map((message) => message.id),
    };
}
