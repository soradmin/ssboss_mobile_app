<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

/**
 * Product pages are a Nuxt SPA, so messengers only see an empty shell.
 * This injects Open Graph tags into that shell and, on Android, hands the
 * product off to the installed app.
 */
class LinkPreviewController extends Controller
{
    public function product(Request $request, $id)
    {
        $html = $this->spaHtml();
        if ($html === '') {
            return view('welcome');
        }

        $product = Product::query()->find($id);
        $public = (int) Config::get('constants.status.PUBLIC', 1);
        if (!$product || (int) $product->status !== $public) {
            return $this->htmlResponse($html);
        }

        $title = $this->productTitle($product);
        $price = $this->productPrice($product);
        $description = $this->productDescription($product, $price);
        $image = $this->productImage($product);
        $url = $request->fullUrl();

        $meta = $this->metaTags($title, $description, $image, $url, $price);
        $html = preg_replace('/<head>/i', '<head>' . $meta, $html, 1);
        $html = str_replace('</body>', $this->appOpenScript((int) $product->id) . '</body>', $html);

        return $this->htmlResponse($html);
    }

    private function spaHtml(): string
    {
        $path = base_path('index.html');
        if (!is_file($path)) {
            return '';
        }
        $html = file_get_contents($path);
        return is_string($html) ? $html : '';
    }

    private function htmlResponse(string $html)
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function productTitle(Product $product): string
    {
        $title = trim((string) ($product->meta_title ?: $product->title));
        if ($title === '') {
            $title = trim(str_replace('-', ' ', (string) $product->slug));
        }
        if ($title === '') {
            $title = 'SSBOSS';
        }
        return $title;
    }

    private function productPrice(Product $product): string
    {
        $offered = (float) $product->offered;
        $selling = (float) $product->selling;
        $price = $offered > 0 ? $offered : $selling;
        if ($price <= 0) {
            return '';
        }
        $rounded = abs($price - round($price)) < 0.001
            ? (string) (int) round($price)
            : number_format($price, 2, '.', '');
        return $rounded . ' сом';
    }

    private function productDescription(Product $product, string $price): string
    {
        $text = trim((string) $product->meta_description);
        if ($text === '') {
            $text = trim(strip_tags((string) ($product->overview ?: $product->description)));
        }
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) > 180) {
            $text = rtrim(mb_substr($text, 0, 177)) . '…';
        }
        if ($price !== '') {
            $text = $text === '' ? $price : ($text . ' — ' . $price);
        }
        if ($text === '') {
            $text = 'SSBOSS — одежда и обувь';
        }
        return $text;
    }

    private function productImage(Product $product): string
    {
        $image = trim((string) $product->image);
        if ($image === '' || strcasecmp($image, 'null') === 0) {
            return 'https://ssboss.shop/favicon.png';
        }
        if (preg_match('#^https?://#i', $image)) {
            return $image;
        }
        return 'https://ssboss.shop/uploads/' . ltrim($image, '/');
    }

    private function metaTags(string $title, string $description, string $image, string $url, string $price): string
    {
        $t = $this->e($title);
        $d = $this->e($description);
        $i = $this->e($image);
        $u = $this->e($url);
        $amount = $this->e(trim(str_replace(' сом', '', $price)));

        $tags = <<<HTML
<title>{$t} — SSBOSS</title>
<meta name="description" content="{$d}">
<meta property="og:site_name" content="SSBOSS">
<meta property="og:type" content="product">
<meta property="og:locale" content="ru_RU">
<meta property="og:title" content="{$t}">
<meta property="og:description" content="{$d}">
<meta property="og:url" content="{$u}">
<meta property="og:image" content="{$i}">
<meta property="og:image:secure_url" content="{$i}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{$t}">
<meta name="twitter:description" content="{$d}">
<meta name="twitter:image" content="{$i}">
<meta name="apple-itunes-app" content="app-id=6759483309, app-argument={$u}">
<link rel="canonical" href="{$u}">
HTML;

        if ($amount !== '') {
            $tags .= <<<HTML
<meta property="product:price:amount" content="{$amount}">
<meta property="product:price:currency" content="TJS">
HTML;
        }

        return $tags;
    }

    /**
     * If the page actually loaded, the OS did not claim the link
     * (in-app browsers skip Universal Links). Hand off to the app.
     * stay=1 stops an Android fallback loop.
     */
    private function appOpenScript(int $id): string
    {
        $id = (int) $id;
        return <<<HTML
<script>
(function(){
  try {
    var q = location.search || "";
    if (/[?&]stay=1(?:&|$)/.test(q)) return;
    var ua = navigator.userAgent || "";
    if (/bot|crawl|spider|preview|facebookexternalhit|facebot|slackbot|twitterbot|linkedinbot|embedly|applebot/i.test(ua)) return;
    if (/Android/i.test(ua)) {
      var fallback = location.origin + location.pathname + (q ? q + "&stay=1" : "?stay=1");
      location.href = "intent://product/{$id}#Intent;scheme=ssboss;package=com.ssboss.ssbossmp;S.browser_fallback_url=" + encodeURIComponent(fallback) + ";end";
      return;
    }
    if (/iPhone|iPad|iPod/i.test(ua)) {
      location.href = "ssboss://product/{$id}";
    }
  } catch (e) {}
})();
</script>
HTML;
    }

    public function appleAppSiteAssociation()
    {
        $path = base_path('.well-known/apple-app-site-association');
        $body = is_file($path) ? file_get_contents($path) : '';
        if (!is_string($body) || $body === '') {
            $body = '{"applinks":{"apps":[],"details":[{"appID":"ST8GGYYN2F.com.ssboss.ssbossmp","paths":["/product/*","/*/product/*","/user/order/*","/order/*"]}]}}';
        }
        return response($body, 200, [
            'Content-Type' => 'application/json',
        ]);
    }

    public function assetLinks()
    {
        $path = base_path('.well-known/assetlinks.json');
        $body = is_file($path) ? file_get_contents($path) : '[]';
        return response($body, 200, [
            'Content-Type' => 'application/json',
        ]);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
