import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resourceFormKey, savedValues } from '../../packages/admin/resources/js/lib/resource-form.ts';
import { loadAdminModule, render } from './support/render.ts';

test('a resource form is a new one per record, so creating a record opens its edit page with a fresh form', () => {
    const users = { key: 'users' };
    assert.equal(resourceFormKey(users, null), 'users:new');
    assert.equal(resourceFormKey(users, { key: '7' }), 'users:7');
    assert.notEqual(resourceFormKey(users, null), resourceFormKey(users, { key: '7' }));
    assert.notEqual(resourceFormKey(users, { key: '7' }), resourceFormKey({ key: 'roles' }, { key: '7' }));
});

test('after a save the form takes the values the server sent back, without the password typed for it', () => {
    const typed = { name: 'Wendy', password: 'Typed-secret-123', password_confirmation: 'Typed-secret-123' };
    const fresh = { name: 'Wendy', password: '', password_confirmation: '' };

    assert.deepEqual(savedValues({ values: fresh }, typed), fresh);
    // A save that leaves the edit page (no values) keeps what was on screen.
    assert.deepEqual(savedValues({}, typed), typed);
    assert.deepEqual(savedValues(undefined, typed), typed);
    assert.deepEqual(savedValues({ values: ['not', 'a', 'record'] }, typed), typed);
});

test('a field error adds a description alongside the existing help text', async () => {
    const { FormSections } = await loadAdminModule<typeof import('../../packages/admin/resources/js/components/resources/form-sections.tsx')>('components/resources/form-sections.tsx');
    const sections = [{
        kind: 'section' as const, columns: 1, title: null, description: null,
        fields: [{
            kind: 'field' as const, type: 'password', name: 'current_password', label: 'Current password',
            required: false, disabled: false, help: 'Needed to change your email address.', placeholder: null, span: 1,
            passwordRules: { min: 12, mixedCase: false, letters: true, numbers: true, symbols: false },
        }],
    }];
    const props = { sections, data: {}, onChange: () => {} };
    const failed = render(FormSections, { ...props, errors: { current_password: 'The password is incorrect.' } });
    const failedDescriptions = ['field-current_password-rules', 'field-current_password-help', 'field-current_password-error'];
    assert.match(failed, /<input[^>]*aria-invalid="true"/);
    assert.ok(failed.includes(`aria-describedby="${failedDescriptions.join(' ')}"`));
    for (const id of failedDescriptions) {
        assert.equal(failed.split(`id="${id}"`).length - 1, 1, id);
    }
    assert.match(failed, /id="field-current_password-error"[^>]*>The password is incorrect\.<\/p>/);

    const valid = render(FormSections, { ...props, errors: {} });
    assert.ok(valid.includes(`aria-describedby="${failedDescriptions.slice(0, 2).join(' ')}"`));
    assert.doesNotMatch(valid, /field-current_password-error/);
});
