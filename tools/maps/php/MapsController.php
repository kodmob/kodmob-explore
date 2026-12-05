<?php

namespace Kodmob\Maps;

use App\Core\Http\Controller;
use Illuminate\Http\JsonResponse;

/** Harita ayarları (herkese açık; gizli bilgi yok): altlıklar, başlangıç merkezi ve yakınlığı. */
final class MapsController extends Controller
{
    public function config(): JsonResponse
    {
        return (new JsonResponse([
            'center' => [39.0, 35.0],
            'zoom' => 6,
            'bases' => MapsModule::bases(),
        ]))->header('Cache-Control', 'public, max-age=300');
    }
}
