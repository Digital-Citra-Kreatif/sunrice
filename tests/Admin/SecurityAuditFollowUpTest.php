<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Media\SafeSvg;
use Sunrice\Admin\Panel;
use Sunrice\Tests\Admin\Fixtures\Product;
use Sunrice\Tests\Admin\Fixtures\ProductResource;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

const FOLLOW_UP_SVG = 'xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"';

it('accepts the SVGs design tools export', function (string $svg) {
    expect(SafeSvg::inspect($svg))->toBe(SafeSvg::SAFE);
})->with([
    'an SVG 1.1 DOCTYPE (Illustrator "Save As", icon sets)' => '<?xml version="1.0" encoding="utf-8"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10"><rect width="1" height="1"/></svg>',
    'Illustrator "Export As" (data-name, enable-background)' => '<svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10" enable-background="new 0 0 10 10" xml:space="preserve"><g id="Layer_2" data-name="Layer 2"><rect width="1" height="1"/></g></svg>',
    'Illustrator with editing data' => '<svg '.FOLLOW_UP_SVG.' xmlns:i="http://ns.adobe.com/AdobeIllustrator/10.0/" xmlns:x="http://ns.adobe.com/Extensibility/1.0/" viewBox="0 0 10 10"><switch><foreignObject requiredExtensions="http://ns.adobe.com/AdobeIllustrator/10.0/" x="0" y="0" width="1" height="1"><i:pgfRef xlink:href="#adobe_illustrator_pgf"/></foreignObject><g i:extraneous="self"><rect width="1" height="1"/></g></switch><i:pgf id="adobe_illustrator_pgf"><![CDATA[eJzLSM3JyQcABiwCFQ==]]></i:pgf></svg>',
    'Inkscape (sodipodi, inkscape, RDF metadata)' => '<svg '.FOLLOW_UP_SVG.' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#" xmlns:cc="http://creativecommons.org/ns#" xmlns:dc="http://purl.org/dc/elements/1.1/" viewBox="0 0 10 10" inkscape:version="1.3" sodipodi:docname="logo.svg"><sodipodi:namedview id="nv" pagecolor="#fff" inkscape:zoom="1"/><metadata><rdf:RDF><cc:Work rdf:about=""><dc:format>image/svg+xml</dc:format></cc:Work></rdf:RDF></metadata><g inkscape:label="Layer 1" inkscape:groupmode="layer"><path d="M0 0h1" sodipodi:nodetypes="cc"/></g></svg>',
    'Figma with an image fill' => '<svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10"><rect width="10" height="10" fill="url(#p)"/><defs><pattern id="p" patternContentUnits="objectBoundingBox" width="1" height="1"><use xlink:href="#img" transform="scale(.1)"/></pattern><image id="img" width="10" height="10" xlink:href="data:image/png;base64,iVBORw0KGgo="/></defs></svg>',
    'a favicon with a dark-mode @media rule and comments' => '<svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10"><style>/* light */ path{fill:#000} @media (prefers-color-scheme: dark){path{fill:#fff}} .a > path{stroke:red}</style><path d="M0 0h1"/></svg>',
    'a SMIL spinner' => '<svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10"><circle cx="5" cy="5" r="4" stroke-dasharray="10"><animateTransform attributeName="transform" type="rotate" from="0 5 5" to="360 5 5" dur="1s" repeatCount="indefinite"/><animate attributeName="stroke-dashoffset" values="0;10;0" dur="1s" repeatCount="indefinite"/></circle></svg>',
]);

it('still refuses SVGs that run code, and tells them from ones it merely can\'t check', function (string $body, string $verdict) {
    expect(SafeSvg::inspect('<svg '.FOLLOW_UP_SVG.' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" xmlns:i="http://ns.adobe.com/AdobeIllustrator/10.0/">'.$body.'</svg>'))->toBe($verdict);
})->with([
    'a script' => ['<script>alert(1)</script>', SafeSvg::DANGEROUS],
    'a script inside editor data' => ['<inkscape:x><script>alert(1)</script></inkscape:x>', SafeSvg::DANGEROUS],
    'HTML in a foreignObject' => ['<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject>', SafeSvg::DANGEROUS],
    'HTML hidden in editor data in a foreignObject' => ['<foreignObject><i:x><div xmlns="http://www.w3.org/1999/xhtml"/></i:x></foreignObject>', SafeSvg::DANGEROUS],
    'an event handler' => ['<rect onload="alert(1)"/>', SafeSvg::DANGEROUS],
    'an animated link' => ['<a><animate attributeName="href" values="javascript:alert(1)"/><rect/></a>', SafeSvg::DANGEROUS],
    'a <set> of a link' => ['<a><set attributeName="href" to="javascript:alert(1)"/><rect/></a>', SafeSvg::DANGEROUS],
    'a MathML link' => ['<math xmlns="http://www.w3.org/1998/Math/MathML" href="javascript:alert(1)"/>', SafeSvg::DANGEROUS],
    'an embedded SVG image' => ['<image href="data:image/svg+xml;base64,PHN2Zy8+"/>', SafeSvg::DANGEROUS],
    '@import behind a comment' => ['<style>/**/@import url(https://evil.test/x.css);</style>', SafeSvg::DANGEROUS],
    'an external image' => ['<image href="https://evil.test/a.png"/>', SafeSvg::UNSUPPORTED],
    'an external sprite' => ['<use href="https://evil.test/s.svg#a"/>', SafeSvg::UNSUPPORTED],
    'an animated external fill' => ['<rect><animate attributeName="fill" values="url(https://evil.test/x#a)"/></rect>', SafeSvg::UNSUPPORTED],
    'a web font' => ['<style>@font-face{font-family:a;src:url(https://evil.test/f.woff)}</style>', SafeSvg::UNSUPPORTED],
    'url() split by a comment' => ['<style>a{fill:u/**/rl(https://evil.test)}</style>', SafeSvg::UNSUPPORTED],
    'an unclosed comment' => ['<style>a{} /* </style>', SafeSvg::UNSUPPORTED],
    'url() between comment marks in strings' => ['<style>a{content:"/*"} rect{fill:url(https://evil.test/x)} b{content:"*/"}</style>', SafeSvg::UNSUPPORTED],
    'the same in a style attribute' => ['<rect style="x:&quot;/*&quot;;fill:url(https://evil.test/x);y:&quot;*/&quot;"/>', SafeSvg::UNSUPPORTED],
    'image-set()' => ['<style>a{background:image-set("https://evil.test/x" 1x)}</style>', SafeSvg::UNSUPPORTED],
    '@import hidden from the check by elements in a style' => ['<style><inkscape:x>/*</inkscape:x>@import url(https://evil.test/x.css);<inkscape:x>*/</inkscape:x></style>', SafeSvg::DANGEROUS],
    'an event handler on editor data' => ['<foreignObject><i:x onmouseover="alert(1)"/></foreignObject>', SafeSvg::DANGEROUS],
    'a script link on editor data' => ['<i:x href="javascript:alert(1)"/>', SafeSvg::DANGEROUS],
]);

it('takes Illustrator\'s namespace entities for an unusual export, not an attack, and a comment marker in a string for text', function () {
    expect(SafeSvg::inspect('<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [<!ENTITY ns_svg "http://www.w3.org/2000/svg"><!ENTITY ns_xlink "http://www.w3.org/1999/xlink">]><svg xmlns="&ns_svg;" xmlns:xlink="&ns_xlink;"><rect/></svg>'))->toBe(SafeSvg::UNSUPPORTED)
        ->and(SafeSvg::inspect('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>'))->toBe(SafeSvg::DANGEROUS)
        ->and(SafeSvg::inspect('<svg '.FOLLOW_UP_SVG.'><style>/* a */ path{fill:#000} b{content:"/* text */"}</style><path d="M0 0h1"/></svg>'))->toBe(SafeSvg::SAFE);
});

it('refuses an SVG it can\'t check with a plain message, and only one with active content as a security event', function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']);
    $refusal = function (string $body): string {
        try {
            app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('logo.svg', '<svg '.FOLLOW_UP_SVG.' viewBox="0 0 10 10">'.$body.'</svg>'));
        } catch (ValidationException $e) {
            return $e->errors()['file'][0];
        }

        throw new RuntimeException('The upload was accepted.');
    };

    expect($refusal('<image href="https://cdn.example.com/photo.png"/>'))->toContain('can\'t be checked as safe')
        ->and(Activity::query()->where('action', 'upload blocked')->count())->toBe(0)
        ->and($refusal('<script>alert(1)</script>'))->toContain('scripts or links')
        ->and(Activity::query()->where('action', 'upload blocked')->count())->toBe(1);

    // The Indonesian message exists.
    $id = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/admin/lang/id.json'), true);
    expect($id)->toHaveKey('This SVG uses something that can\'t be checked as safe, such as an external image or font, so it can\'t be uploaded. Export it again as a plain SVG, or upload a PNG.');

    // An Inkscape logo uploads.
    $media = app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('logo.svg', '<svg '.FOLLOW_UP_SVG.' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 10 10" inkscape:version="1.3"><path d="M0 0h1"/></svg>'));
    expect($media->mime_type)->toBe('image/svg+xml');
});

/** Everyone may see, edit and delete products one by one; none in bulk. */
final class NoBulkProductPolicy
{
    public function viewAny(mixed $user): bool
    {
        return true;
    }

    public function view(mixed $user, Product $product): bool
    {
        return true;
    }

    public function update(mixed $user, Product $product): bool
    {
        return true;
    }

    public function updateAny(mixed $user): bool
    {
        return false;
    }

    public function delete(mixed $user, Product $product): bool
    {
        return true;
    }

    public function deleteAny(mixed $user): bool
    {
        return false;
    }
}

it('holds single records to the policy\'s per-record abilities, not its bulk ones, when checking before the lookup', function () {
    Product::createTables();
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->resources(ProductResource::class))));
    Gate::policy(Product::class, NoBulkProductPolicy::class);
    $one = Product::query()->create(['name' => 'One', 'sku' => 'ONE', 'price' => 10]);
    $two = Product::query()->create(['name' => 'Two', 'sku' => 'TWO', 'price' => 10]);
    actingAs(adminUser(Panel::ACCESS));

    get("/admin/shop/products/{$one->id}/edit")->assertOk();
    put("/admin/shop/products/{$one->id}", ['name' => 'Uno', 'sku' => 'ONE', 'price' => 10, 'status' => 'draft'])->assertSessionHasNoErrors();
    delete("/admin/shop/products/{$one->id}")->assertRedirect();
    expect(Product::query()->whereKey($one->id)->exists())->toBeFalse();
    // In bulk: deleteAny says no.
    post('/admin/shop/products/bulk', ['action' => 'delete', 'ids' => [$two->id]])->assertForbidden();
});

it('tells no one who may not use a resource which of its records exist', function () {
    Product::createTables();
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->resources(ProductResource::class))));
    $product = Product::query()->create(['name' => 'One', 'sku' => 'ONE', 'price' => 10]);

    actingAs(adminUser(Panel::ACCESS));
    get("/admin/shop/products/{$product->id}/edit")->assertForbidden();
    get('/admin/shop/products/999999/edit')->assertForbidden();
    delete('/admin/shop/products/999999')->assertForbidden();

    // May edit without the view permission, as before: the record is checked.
    actingAs(adminUser(Panel::ACCESS, 'shop.products.update'));
    get("/admin/shop/products/{$product->id}/edit")->assertOk();
    get('/admin/shop/products/999999/edit')->assertNotFound();
});
