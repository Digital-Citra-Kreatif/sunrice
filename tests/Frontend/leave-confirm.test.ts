import assert from 'node:assert/strict';
import { test } from 'node:test';
import { askBeforeClosing, askToLeave, leave, leaveQuestion, stay, subscribeLeave } from '../../packages/admin/resources/js/lib/leave-confirm.ts';

test('asks before leaving, and goes on only when told to', () => {
    let changes = 0;
    let left = 0;
    const unsubscribe = subscribeLeave(() => { changes++; });

    askToLeave(() => { left++; });
    assert.equal(leaveQuestion(), 'page');
    stay();
    assert.equal(leaveQuestion(), null);
    assert.equal(left, 0, 'staying keeps the page');

    askToLeave(() => { left++; });
    leave();
    assert.equal(left, 1);
    assert.equal(leaveQuestion(), null);
    leave();
    assert.equal(left, 1, 'once');
    assert.equal(changes, 5);
    unsubscribe();
});

test('a dialog asks before it closes with something typed in it, and only then', () => {
    const opened: boolean[] = [];
    const note = (open: boolean) => { opened.push(open); };

    askBeforeClosing(false, note)(false);
    askBeforeClosing(true, note)(true);
    assert.deepEqual([opened, leaveQuestion()], [[false, true], null]);

    askBeforeClosing(true, note)(false);
    assert.deepEqual([opened.length, leaveQuestion()], [2, 'dialog']);
    stay();
    assert.deepEqual([opened.length, leaveQuestion()], [2, null], 'it stays open');

    askBeforeClosing(true, note)(false);
    leave();
    assert.deepEqual([opened, leaveQuestion()], [[false, true, false], null]);
});

test('files chosen in a dialog have a question of their own; anything else truthy is typed work', () => {
    let open = true;
    askBeforeClosing('choice', (next) => { open = next; })(false);
    assert.equal(leaveQuestion(), 'choice');
    leave();
    assert.equal(open, false);

    askBeforeClosing('a note' as unknown as boolean, () => {})(false);
    assert.equal(leaveQuestion(), 'dialog');
    stay();
});
