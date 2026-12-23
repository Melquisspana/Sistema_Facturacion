<?php

namespace App\Http\Controllers\Claude;

use App\Http\Controllers\Controller;
use App\Http\Requests\Claude\BorradorClaudeRequest;
use App\Services\Dte\BorradorDeClaude;
use Illuminate\Http\JsonResponse;

/** Claude deja un crédito fiscal en borrador. El trabajo es de {@see BorradorDeClaude}. */
class BorradorClaudeController extends Controller
{
    public function __invoke(BorradorClaudeRequest $request, BorradorDeClaude $borradores): JsonResponse
    {
        $respuesta = $borradores->dejar($request->validated());

        return response()->json($respuesta, match ($respuesta['estado']) {
            'hecho' => 201,
            'ya_estaba' => 200,
            default => 422,
        });
    }
}
