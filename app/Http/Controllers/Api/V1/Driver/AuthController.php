<?php

namespace App\Http\Controllers\Api\V1\Driver;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\DeliveryDriver;
use App\Support\StorageUrl;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'               => 'required|string|max:100',
            'phone'              => 'required|string|max:20|unique:delivery_drivers,phone',
            'email'              => 'nullable|email|max:150|unique:users,email',
            'password'           => ['required', Password::min(6)],
            'city'               => 'required|string|max:100',
            'zone'               => 'nullable|string|max:100',
            'vehicle_type'       => 'required|in:moto,velo,voiture',
            'vehicle_plate'      => 'nullable|string|max:20',
            'cni_number'         => 'nullable|string|max:30',
            'photo'              => 'nullable|file|image|max:5120',
            'cni_photo'          => 'nullable|file|image|max:5120',
            'license_photo'      => 'nullable|file|image|max:5120',
            'vehicle_photo'      => 'nullable|file|image|max:5120',
        ]);

        $user = User::create([
            'name'     => $data['name'],
            'email'    => $data['email'] ?? null,
            'phone'    => $data['phone'],
            'password' => Hash::make($data['password']),
        ]);
        // 'role' est dans $guarded — assigner après create()
        $user->role = UserRole::DELIVERY_DRIVER;
        $user->save();

        $photoPath   = $request->hasFile('photo')         ? $this->storeDriverFile($request->file('photo'),         'drivers/photos')  : null;
        // Pièces d'identité : stockage privé (App\Support\PrivateDocuments), jamais dans le dossier public
        $cniPath     = $request->hasFile('cni_photo')     ? \App\Support\PrivateDocuments::store($request->file('cni_photo'),     'drivers/cni')     : null;
        $licensePath = $request->hasFile('license_photo') ? \App\Support\PrivateDocuments::store($request->file('license_photo'), 'drivers/license') : null;
        $vehiclePath = $request->hasFile('vehicle_photo') ? $this->storeDriverFile($request->file('vehicle_photo'), 'drivers/vehicle') : null;

        DeliveryDriver::create([
            'user_id'             => $user->id,
            'name'                => $data['name'],
            'phone'               => $data['phone'],
            'email'               => $data['email'] ?? null,
            'city'                => $data['city'],
            'zone'                => $data['zone'] ?? null,
            'vehicle_type'        => $data['vehicle_type'],
            'vehicle_plate'       => $data['vehicle_plate'] ?? null,
            'token'               => Str::random(64),
            'cni_number'          => $data['cni_number'],
            'photo_path'          => $photoPath,
            'cni_photo_path'      => $cniPath,
            'license_photo_path'  => $licensePath,
            'vehicle_photo_path'  => $vehiclePath,
            'verification_status' => 'pending',
            'is_active'           => false,
            'is_available'        => false,
        ]);

        return response()->json([
            'message' => 'Inscription reçue. Votre dossier est en cours de vérification (24-48h).',
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone'    => 'required|string',
            'password' => 'required|string',
        ]);

        $driver = DeliveryDriver::where('phone', $data['phone'])->first();

        if (!$driver) {
            return response()->json(['message' => 'Compte introuvable.'], 404);
        }

        $user = $driver->user;

        if (!$user || !Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Mot de passe incorrect.'], 401);
        }

        if ($driver->verification_status === 'rejected') {
            return response()->json(['message' => 'Votre dossier a été refusé. Contactez le support.'], 403);
        }

        if ($driver->verification_status === 'suspended') {
            return response()->json(['message' => 'Votre compte est suspendu. Contactez le support.'], 403);
        }

        $user->tokens()->where('name', 'driver-app')->delete();
        $token = $user->createToken('driver-app')->plainTextToken;

        return response()->json([
            'token'  => $token,
            'driver' => $this->formatDriver($driver),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->formatDriver($request->user()->deliveryDriver));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Déconnecté.']);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $driver = $request->user()->deliveryDriver;

        Log::info('Driver updateProfile called', [
            'driver_id'  => $driver?->id,
            'fields'     => array_keys($request->all()),
            'has_photo'  => $request->hasFile('photo'),
            'method'     => $request->method(),
        ]);

        $data = $request->validate([
            'name'          => 'sometimes|string|max:100',
            'city'          => 'sometimes|string|max:100',
            'zone'          => 'sometimes|nullable|string|max:100',
            'vehicle_type'  => 'sometimes|in:moto,velo,voiture',
            'vehicle_plate' => 'sometimes|nullable|string|max:20',
            'photo'         => 'sometimes|file|image|max:5120',
        ]);

        if ($request->hasFile('photo')) {
            $path = $this->storeDriverFile($request->file('photo'), 'drivers/photos');
            if ($path) {
                if ($driver->photo_path) {
                    Storage::disk('public')->delete($driver->photo_path);
                }
                $data['photo_path'] = $path;
            }
        }
        unset($data['photo']);

        $driver->update($data);

        if (isset($data['name'])) {
            $request->user()->update(['name' => $data['name']]);
        }

        return response()->json([
            'message' => 'Profil mis à jour.',
            'driver'  => $this->formatDriver($driver->fresh()),
        ]);
    }

    public function updateFcmToken(Request $request): JsonResponse
    {
        $data = $request->validate(['fcm_token' => 'required|string|max:255']);
        $request->user()->deliveryDriver->update(['fcm_token' => $data['fcm_token']]);
        return response()->json(['message' => 'Token FCM mis à jour.']);
    }

    private function storeDriverFile($file, string $directory): ?string
    {
        $disk = Storage::disk('public');
        $dirPath = $disk->path($directory);

        if (!is_dir($dirPath)) {
            mkdir($dirPath, 0775, true);
        }

        if (!is_writable($dirPath)) {
            @chmod($dirPath, 0775);
        }

        $path = $file->store($directory, 'public');

        if (!$path) {
            Log::error("Driver file upload failed", [
                'directory' => $directory,
                'dir_path' => $dirPath,
                'is_dir' => is_dir($dirPath),
                'is_writable' => is_writable($dirPath),
                'file_size' => $file->getSize(),
                'file_error' => $file->getError(),
            ]);
            return null;
        }

        $fullPath = $disk->path($path);
        @chmod($fullPath, 0664);

        return $path;
    }

    private function formatDriver(DeliveryDriver $driver): array
    {
        return [
            'id'                  => $driver->id,
            'name'                => $driver->name,
            'phone'               => $driver->phone,
            'city'                => $driver->city,
            'zone'                => $driver->zone,
            'vehicle_type'        => $driver->vehicle_type,
            'vehicle_plate'       => $driver->vehicle_plate,
            'verification_status' => $driver->verification_status,
            'is_active'           => $driver->is_active,
            'is_available'        => $driver->is_available,
            'rating'              => $driver->rating !== null ? (float) $driver->rating : null,
            'total_deliveries'    => (int) ($driver->total_deliveries ?? 0),
            'total_earnings_xof'  => (int) ($driver->total_earnings_xof ?? 0),
            'photo_url'           => StorageUrl::url($driver->photo_path),
        ];
    }
}
