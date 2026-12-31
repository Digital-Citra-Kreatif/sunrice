import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { formatBytes, mediaKind, uploadProblem } from '../../packages/admin/resources/js/components/media/format.ts';

test('formats file sizes', () => {
    assert.equal(formatBytes(512), '512 B');
    assert.equal(formatBytes(1536), '1.5 KB');
    assert.equal(formatBytes(20 * 1024 * 1024), '20 MB');
});

test('checks uploads before sending them', () => {
    const accept = '.jpg,.png,.pdf';
    assert.equal(uploadProblem({ name: 'photo.JPG', size: 1000 }, 10, accept), null);
    assert.equal(uploadProblem({ name: 'shell.php', size: 10 }, 10, accept), '.php files can\'t be uploaded.');
    assert.equal(uploadProblem({ name: 'README', size: 10 }, 10, accept), 'Files without an extension can\'t be uploaded.');
    assert.equal(uploadProblem({ name: 'big.pdf', size: 11 * 1024 }, 10, accept), 'Larger than the 10 KB limit.');
});

test('tells the kind of a file', () => {
    assert.equal(mediaKind('image/svg+xml'), 'image');
    assert.equal(mediaKind('video/mp4'), 'video');
    assert.equal(mediaKind('application/pdf'), 'document');
});

test('labels the SEO share image picker trigger with its action and field name', () => {
    const settings = readFileSync(new URL('../../packages/cms/resources/js/pages/Seo/Edit.tsx', import.meta.url), 'utf8');
    const picker = readFileSync(new URL('../../packages/admin/resources/js/components/media/media-picker.tsx', import.meta.url), 'utf8');

    assert.match(settings, /<Label id="seo-image-label" htmlFor="seo-image-trigger">.*Default share image/);
    assert.match(settings, /<MediaPickerInput id="seo-image" triggerLabelId="seo-image-label"/);
    assert.match(picker, /const triggerId = triggerLabelId \? `\$\{id\}-trigger`/);
    assert.match(picker, /<Button id=\{triggerId\} aria-label=\{triggerLabelId \? triggerText : undefined\}/);
    assert.match(picker, /aria-labelledby=\{triggerLabelId \? `\$\{triggerId\} \$\{triggerLabelId\}`/);
});

test('the media picker asks before it closes with files chosen or uploading', () => {
    const picker = readFileSync(new URL('../../packages/admin/resources/js/components/media/media-picker.tsx', import.meta.url), 'utf8');
    assert.match(picker, /<Dialog open dirty=\{\(selected\.length > 0 \|\| uploading\) && 'choice'\}/);
});
