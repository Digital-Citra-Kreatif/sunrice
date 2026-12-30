<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Sunrice\Admin\Actions\Permissions\SeedRoles;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Forms\SubmitForm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Mail\SubmissionReceived;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Form;
use Sunrice\Cms\Notifications\FormEmail;
use Sunrice\Notifications\Context;
use Sunrice\Notifications\Deliver;
use Sunrice\Notifications\Engine;
use Sunrice\Notifications\Letter;
use Sunrice\Notifications\NotificationsPlugin;
use Sunrice\Notifications\Registry;
use Sunrice\Notifications\Store;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make())->plugin(NotificationsPlugin::make()));
    Blueprint::query()->create(['handle' => 'query', 'title' => 'Query', 'fields' => [
        ['handle' => 'contact', 'type' => 'text', 'validation' => ['email']],
        ['handle' => 'answer', 'type' => 'text'],
    ]]);
    $this->form = Form::query()->create(['handle' => 'quote', 'blueprint' => 'query', 'title' => 'Quote', 'notify' => ['TEAM@example.com', 'team@example.com']]);
    $this->input = ['contact' => 'visitor@example.com', 'answer' => '<script>private</script>'];
});

it('chooses a matching form rule once and never shares private data with the receipt', function () {
    Mail::fake();
    $rule = app(Registry::class)->get('cms.submission')->defaults();
    $rule['conditions'][] = ['field' => 'form', 'op' => '=', 'value' => 'quote'];
    $rule['messages']['en']['subject'] = 'Request · {form}';
    $rule['messages']['en']['body'] = '<p onclick="bad()">Hello</p>';
    app(Store::class)->save(null, $rule);
    $this->form->update(['receipt_field' => 'contact']);
    $submission = app(SubmitForm::class)->handle($this->form, $this->input);
    FormEmail::submission($submission);
    app(SubmitForm::class)->handle($this->form, $this->input);
    $other = Form::query()->create(['handle' => 'jobs', 'blueprint' => 'query', 'title' => 'Jobs', 'notify' => ['jobs@example.com']]);
    app(SubmitForm::class)->handle($other, $this->input);

    Mail::assertSent(SubmissionReceived::class, 3);
    Mail::assertSent(SubmissionReceived::class, fn ($mail) => $mail->hasTo('jobs@example.com') && $mail->subject === 'New submission · jobs');
    $team = Mail::sent(SubmissionReceived::class)->first();
    expect($team->subject)->toBe('Request · quote')
        ->and($team->render())->toContain('&lt;script&gt;private', 'Hello')->not->toContain('onclick=');
    Mail::assertSent(Letter::class, 1);
    $receipt = Mail::sent(Letter::class)->first();
    expect($receipt->hasTo('visitor@example.com'))->toBeTrue()
        ->and($receipt->render())->toContain('Thank you')->not->toContain('private', 'team@example.com', '/admin/', 'visitor@example.com')
        ->and($receipt->attachments)->toBeEmpty()
        ->and(DB::table('sn_deliveries')->whereNotNull('payload')->count())->toBe(0);
});

it('requires explicit email validation and does not queue for a rolled back submission', function () {
    Mail::fake();
    DB::beginTransaction();
    app(SubmitForm::class)->handle($this->form, $this->input);
    Mail::assertNothingSent();
    DB::rollBack();
    expect(DB::table('sn_deliveries')->count())->toBe(0);
    $this->form->update(['receipt_field' => 'answer']);
    app(SubmitForm::class)->handle($this->form, ['answer' => 'other@example.com']);
    Mail::assertSentCount(1);
    Mail::assertNotSent(Letter::class);
});

it('checks routing again before retry and isolates history by tenant', function () {
    Mail::fake();
    Queue::fake();
    app(SubmitForm::class)->handle($this->form, $this->input);
    $row = DB::table('sn_deliveries')->sole();
    expect($row->payload)->not->toContain('private', 'example.com');
    $this->form->update(['notify' => []]);
    app(Engine::class)->retry($row->id);
    Queue::assertPushed(Deliver::class, 2);
    Queue::pushed(Deliver::class)->each(fn ($job) => $job->handle(app(Context::class)));
    expect(DB::table('sn_deliveries')->sole()->status)->toBe('skipped');
    Mail::assertNothingSent();
    app()->instance(Context::class, new class extends Context
    {
        public function tenant(): string
        {
            return 'another';
        }
    });
    expect(app(Store::class)->table('sn_deliveries')->count())->toBe(0);
});

it('guards the shared editor and previews only synthetic data without recipient overrides', function () {
    Mail::fake();
    config(['inertia.testing.ensure_pages_exist' => false]);
    $url = '/admin/email-notifications';
    app(SeedRoles::class)->handle();
    actingAs(adminUser(Panel::ACCESS)->assignRole('administrator'));
    get($url)->assertForbidden();
    actingAs(adminUser(Panel::ACCESS, 'notifications.manage'));
    get($url)->assertOk();
    $rule = app(Registry::class)->get('cms.submission')->defaults();
    $data = ['action' => 'preview', 'rule' => $rule, 'locale' => 'id'];
    postJson($url, $data)->assertOk()->assertJsonPath('title', 'Kiriman baru · contact');
    postJson($url, ['action' => 'test', 'rule' => $rule])->assertForbidden();
    postJson($url, ['action' => 'retry', 'key' => 'unknown'])->assertForbidden();
    $rule['addresses'] = ['attacker@example.com'];
    expect(fn () => app(Store::class)->save(null, $rule))->toThrow(InvalidArgumentException::class);
    Mail::assertNothingSent();
});

it('renders separate Indonesian MIME messages with no files or answers in the receipt', function () {
    config(['mail.default' => 'array', 'sunrice-cms.locales' => ['en', 'id']]);
    Storage::fake('local');
    $blueprint = Blueprint::query()->sole();
    $blueprint->update(['fields' => [...$blueprint->fields, ['handle' => 'cv', 'type' => 'file', 'config' => ['types' => 'pdf']]]]);
    $this->form->update(['receipt_field' => 'contact']);
    $input = $this->input + ['cv' => UploadedFile::fake()->create('private.pdf', 10, 'application/pdf')];
    DB::beginTransaction();
    app(SubmitForm::class)->handle($this->form, $input, 'id');
    DB::rollBack();
    app(SubmitForm::class)->handle($this->form, $input, 'id');
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(2);
    $team = $messages->first()->getOriginalMessage();
    $visitor = $messages->last()->getOriginalMessage();
    expect($team->getSubject())->toBe('Kiriman baru · quote')
        ->and($team->getHtmlBody())->toContain('private.pdf', 'Rincian kiriman', '&lt;script&gt;')
        ->and($visitor->getTo())->toHaveCount(1)
        ->and($visitor->getTo()[0]->getAddress())->toBe('visitor@example.com')
        ->and($visitor->getHtmlBody())->toContain('Terima kasih')->not->toContain('private', '/admin/', 'form-uploads', 'team@example.com')
        ->and($visitor->getAttachments())->toBeEmpty();
});

it('allows privileged staff to retry a failed preparation once and see redacted history', function () {
    Mail::fake();
    Queue::fake();
    config(['inertia.testing.ensure_pages_exist' => false]);
    app(SubmitForm::class)->handle($this->form, $this->input);
    $row = DB::table('sn_deliveries')->sole();
    DB::table('sn_deliveries')->update(['status' => 'failed']);
    $url = '/admin/email-notifications';
    actingAs(adminUser(Panel::ACCESS, 'notifications.manage', 'notifications.history', 'notifications.retry'));
    get($url)->assertOk()->assertSee($row->id)->assertDontSee('team@example.com')->assertDontSee($row->payload);
    postJson($url, ['action' => 'retry', 'key' => $row->id])->assertNoContent();
    Queue::pushed(Deliver::class)->each(fn ($job) => $job->handle(app(Context::class)));
    Mail::assertSentCount(1);
    postJson($url, ['action' => 'retry', 'key' => $row->id])->assertStatus(409);
});

it('registers only the two form events and keeps legacy queued submissions renderable', function () {
    Mail::fake();
    $keys = array_keys(app(Registry::class)->all());
    expect(array_values(array_filter($keys, fn ($key) => str_starts_with($key, 'cms.'))))
        ->toBe(['cms.submission', 'cms.receipt']);
    $submission = app(SubmitForm::class)->handle($this->form, $this->input);
    Mail::assertSentCount(1);
    Mail::assertNotSent(Letter::class);
    Mail::assertNothingQueued();
    $legacy = unserialize(serialize((new SubmissionReceived($submission))->to('original@example.com')));
    expect($legacy->hasTo('original@example.com'))->toBeTrue()
        ->and($legacy->envelope()->subject)->toBe('New submission: Quote')
        ->and($legacy->render())->toContain('&lt;script&gt;private')->not->toContain('Submission details');
});

it('does not send a second message when the receipt address is already on the team', function () {
    Mail::fake();
    $this->form->update(['receipt_field' => 'contact']);
    app(SubmitForm::class)->handle($this->form, ['contact' => 'Team@example.com']);
    Mail::assertSent(SubmissionReceived::class, 1);
    Mail::assertNotSent(Letter::class);
    expect(DB::table('sn_deliveries')->count())->toBe(1);
});

it('blocks form notification edits while impersonating an authorized editor', function () {
    app(SeedRoles::class)->handle();
    $editor = adminUser(Panel::ACCESS, 'notifications.manage');
    $rule = app(Registry::class)->get('cms.receipt')->defaults();
    $rule['enabled'] = false;
    actingAs(adminUser()->assignRole('super-admin'));
    $this->post("/admin/users/{$editor->id}/actions/impersonate")->assertRedirect('/admin');
    postJson('/admin/email-notifications', ['action' => 'save', 'key' => 'system:cms.receipt', 'rule' => $rule])->assertForbidden();
    expect(app(Store::class)->rules()['system:cms.receipt']['enabled'])->toBeTrue();
});

it('names the form events in the language of the panel and offers the forms by title', function () {
    Form::query()->create(['handle' => 'quote-2', 'blueprint' => 'query', 'title' => 'Quote']);
    Form::query()->create(['handle' => 'jobs', 'blueprint' => 'query', 'title' => 'Jobs']);
    $gone = Form::query()->create(['handle' => 'gone', 'blueprint' => 'query', 'title' => 'Gone']);
    $rule = app(Registry::class)->get('cms.submission')->defaults();
    $rule['conditions'][] = ['field' => 'form', 'op' => '=', 'value' => 'gone'];
    $rule['name'] = 'Our own name';
    $key = app(Store::class)->save(null, $rule);
    $gone->delete();

    $english = app(Registry::class)->get('cms.submission')->editor();
    expect($english['label'])->toBe('CMS · New submission')
        ->and($english['labels'])->toBe(['fields' => ['form' => 'Form'], 'recipients' => ['team' => 'The email addresses and roles set on the form'], 'attachments' => []])
        ->and($english['choices'])->toBe(['form' => [
            ['value' => 'jobs', 'label' => 'Jobs'],
            ['value' => 'quote', 'label' => 'Quote (quote)'],
            ['value' => 'quote-2', 'label' => 'Quote (quote-2)'],
        ]])
        ->and($english['overlap'])->toContain('replaces the built-in one');
    app()->setLocale('id');
    $receipt = app(Registry::class)->get('cms.receipt')->editor();
    expect($receipt['label'])->toBe('CMS · Pesan diterima')
        ->and($receipt['labels'])->toBe(['fields' => ['form' => 'Formulir'], 'recipients' => ['submitter' => 'Pengunjung yang mengirim formulir'], 'attachments' => []])
        ->and($receipt['overlap'])->toContain('menggantikan notifikasi bawaan');

    // A condition for a form that is gone stays as it was, and can still be saved.
    config(['inertia.testing.ensure_pages_exist' => false]);
    actingAs(adminUser(Panel::ACCESS, 'notifications.manage'));
    get("/admin/email-notifications/{$key}/edit")->assertOk();
    postJson('/admin/email-notifications', ['action' => 'save', 'key' => $key, 'rule' => app(Store::class)->rules()[$key]])->assertOk();
    expect(app(Store::class)->rules()[$key])->toMatchArray(['name' => 'Our own name', 'conditions' => [['field' => 'form', 'op' => '=', 'value' => 'gone']]]);
});

it('asks for the forms once per event, however many there are', function () {
    foreach (range(1, 60) as $number) {
        Form::query()->create(['handle' => "form-{$number}", 'blueprint' => 'query', 'title' => "Form {$number}"]);
    }
    $event = app(Registry::class)->get('cms.submission');
    DB::enableQueryLog();
    expect($event->editor()['choices']['form'])->toHaveCount(61)
        ->and(DB::getQueryLog())->toHaveCount(1);
});
