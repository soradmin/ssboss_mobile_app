<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;

/**
 * Catalog cards were switched to the original photo so nothing is cropped.
 * Those files are ~600 KB each. This serves a width-limited copy that keeps
 * the full frame, then saves it so the next hit is a static file.
 */
class CardImageController extends Controller
{
    public function show(Request $request, $file)
    {
        $file = basename((string) $file);
        if (!preg_match('/^product-[A-Za-z0-9._-]+\.(jpe?g|png|webp)$/i', $file)) {
            abort(404);
        }

        $src = base_path('uploads' . DIRECTORY_SEPARATOR . $file);
        if (!is_file($src)) {
            abort(404);
        }

        $destName = 'card-' . $file;
        $dest = base_path('uploads' . DIRECTORY_SEPARATOR . $destName);

        if (!is_file($dest) || filemtime($dest) < filemtime($src)) {
            $manager = new ImageManager(new Driver());
            $image = $manager->read($src);
            $image->scaleDown(width: 720);
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($ext === 'png') {
                $image->save($dest);
            } elseif ($ext === 'webp') {
                $image->toWebp(75)->save($dest);
            } else {
                $image->toJpeg(75)->save($dest);
            }
        }

        $type = 'image/jpeg';
        $ext = strtolower(pathinfo($dest, PATHINFO_EXTENSION));
        if ($ext === 'png') {
            $type = 'image/png';
        } elseif ($ext === 'webp') {
            $type = 'image/webp';
        }

        return response()->file($dest, [
            'Content-Type' => $type,
            'Cache-Control' => 'public, max-age=2592000',
        ]);
    }
}
