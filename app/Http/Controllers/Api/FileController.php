<?php

namespace App\Http\Controllers\Api;

use App\Entities\User;
use App\Http\Controllers\Controller;
use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Http\JsonResponse;

class FileController extends Controller
{
    public function __construct(private readonly CloudinaryService $cloudinary) {}

    public function uploadSignature(): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user();

        return response()->json($this->cloudinary->createUploadSignature($user));
    }
}
