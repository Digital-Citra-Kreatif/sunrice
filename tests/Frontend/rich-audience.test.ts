import assert from 'node:assert/strict';
import { test } from 'node:test';
import { parseRolesJson, rolesJson, validAudience, parseAudienceToken } from '../../packages/admin/resources/js/lib/rich-audience.ts';

test('role choices survive editor serialization including punctuation', () => {
    const roles = ['premium', 'Commas, "quotes"', '中文'];
    assert.deepEqual(parseRolesJson(rolesJson(roles)), roles);
    assert.equal(validAudience('roles', roles), true);
    assert.equal(validAudience('members', []), true);
});

test('invalid role lists cannot silently narrow exclusions', () => {
    for (const json of [null, '', '{}', '["premium", false]', '[""]']) {
        assert.equal(validAudience('except', parseRolesJson(json)), false);
    }
    assert.equal(parseAudienceToken('unknown'), null);
});
