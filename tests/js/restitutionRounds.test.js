import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { consultantIdsAlreadyPresented } from '../../resources/js/lib/restitutionRounds.js';

describe('consultantIdsAlreadyPresented', () => {
    const rounds = [
        {
            pairs: [
                { consultant_group_id: 10, direction_group_id: 20 },
                { consultant_group_id: '11', direction_group_id: 21 },
            ],
        },
        {
            pairs: [
                { consultant_group_id: '', direction_group_id: 10 },
                { consultant_group_id: 30, direction_group_id: 11 },
            ],
        },
    ];

    it('offers every team in the first round', () => {
        assert.equal(consultantIdsAlreadyPresented(rounds, 0).size, 0);
    });

    it('blocks consultants from earlier rounds and leaves direction teams available', () => {
        assert.deepEqual([...consultantIdsAlreadyPresented(rounds, 1)].sort(), ['10', '11']);
    });

    it('keeps every earlier presenter blocked, including a team that later plays direction', () => {
        assert.deepEqual([...consultantIdsAlreadyPresented(rounds, 2)].sort(), ['10', '11', '30']);
        assert.equal(consultantIdsAlreadyPresented(rounds, 2).has('20'), false);
        assert.equal(consultantIdsAlreadyPresented(rounds, 2).has('21'), false);
    });

    it('returns nothing when the rounds are missing', () => {
        assert.equal(consultantIdsAlreadyPresented(null, 2).size, 0);
    });
});
