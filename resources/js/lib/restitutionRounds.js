export function consultantIdsAlreadyPresented(rounds, roundIndex) {
    const ids = new Set();

    if (!Array.isArray(rounds) || roundIndex <= 0) {
        return ids;
    }

    for (const round of rounds.slice(0, roundIndex)) {
        for (const pair of round?.pairs ?? []) {
            const id = pair?.consultant_group_id;

            if (id === '' || id == null) {
                continue;
            }

            ids.add(String(id));
        }
    }

    return ids;
}
