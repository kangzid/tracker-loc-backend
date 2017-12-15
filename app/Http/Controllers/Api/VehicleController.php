<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Services\ActivityLogService;
use App\Models\Location;
use App\Events\LocationUpdated;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class VehicleController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicles = Vehicle::with('latestLocation')
            ->where('admin_id', $adminId)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json($vehicles);
    }

    public function store(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'vehicle_number' => 'required|string|unique:vehicles,vehicle_number',
            'vehicle_type' => 'required|string',
            'brand' => 'nullable|string',
            'model' => 'nullable|string',
            'year' => 'nullable|integer|min:1900|max:' . (date('Y') + 1),
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $vehicle = new Vehicle($request->only([
            'vehicle_number',
            'vehicle_type',
            'brand',
            'model',
            'year',
        ]));
        $vehicle->admin_id = $request->user()->id;
        $vehicle->save();

        // Generate tracking token automatically
        $token = $vehicle->generateTrackingToken();

        return response()->json([
            'vehicle' => $vehicle,
            'tracking_token' => $token,
            'message' => 'Vehicle created successfully. Save this tracking token for your GPS device.'
        ], 201);
    }

    public function show(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::with('latestLocation')
            ->where('admin_id', $adminId)
            ->findOrFail($id);
        ActivityLogService::log($request, 'vehicle', 'update', "Memperbarui data kendaraan: {$vehicle->name} ({$vehicle->license_plate})");
        return response()->json($vehicle);
    }

    public function update(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::where('admin_id', $adminId)->findOrFail($id);

        $validator = Validator::make($request->all(), [
            'vehicle_number' => 'sometimes|required|string|unique:vehicles,vehicle_number,' . $id,
            'vehicle_type' => 'sometimes|required|string',
            'brand' => 'nullable|string',
            'model' => 'nullable|string',
            'year' => 'nullable|integer|min:1900|max:' . (date('Y') + 1),
            'is_active' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $vehicle->update($request->only([
            'vehicle_number',
            'vehicle_type',
            'brand',
            'model',
            'year',
            'is_active',
        ]));

        return response()->json($vehicle);
    }

    public function destroy(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::where('admin_id', $adminId)->findOrFail($id);

        // Cascade delete: hapus semua location history yang terkait dengan vehicle ini
        Location::where('trackable_type', Vehicle::class)
            ->where('trackable_id', $id)
            ->delete();

        // Kemudian hapus vehicle-nya
        ActivityLogService::log($request, 'vehicle', 'delete', "Menghapus kendaraan: {$vehicle->name} ({$vehicle->license_plate})");
        $vehicle->delete();

        return response()->json(['message' => 'Vehicle and all location history deleted successfully']);
    }

    public function activeVehicles(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicles = Vehicle::with('latestLocation')
            ->where('admin_id', $adminId)
            ->where('is_active', true)
            ->get();

        return response()->json($vehicles);
    }

    public function inactiveVehicles(Request $request)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicles = Vehicle::with('latestLocation')
            ->where('admin_id', $adminId)
            ->where('is_active', false)
            ->get();

        return response()->json($vehicles);
    }

    public function updateLocation(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'speed' => 'nullable|numeric',
            'accuracy' => 'nullable|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::where('admin_id', $adminId)->findOrFail($id);

        // Update vehicle table
        $vehicle->update([
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'last_location_update' => now(),
        ]);

        // Save to locations table for history
        $location = Location::create([
            'trackable_type' => Vehicle::class,
            'trackable_id' => $id,
            'latitude' => $request->latitude,
            'longitude' => $request->longitude,
            'speed' => $request->speed,
            'accuracy' => $request->accuracy,
            'recorded_at' => now(),
        ]);

        // Broadcast location update via WebSocket untuk real-time tracking
        LocationUpdated::dispatch(
            'vehicle',
            $id,
            $request->latitude,
            $request->longitude,
            $request->speed,
            $request->accuracy,
            now(),
            $vehicle->vehicle_number
        );

        return response()->json([
            'vehicle' => $vehicle,
            'location' => $location
        ]);
    }

    public function regenerateToken(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::where('admin_id', $adminId)->findOrFail($id);

        $newToken = $vehicle->regenerateTrackingToken();

        return response()->json([
            'message' => 'Tracking token regenerated successfully. Update your GPS device with new token.',
            'vehicle_id' => $vehicle->id,
            'vehicle_number' => $vehicle->vehicle_number,
            'tracking_token' => $newToken,
            'generated_at' => $vehicle->token_generated_at,
        ]);
    }

    public function getToken(Request $request, $id)
    {
        if (!$request->user()->isAdmin() && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $adminId = $request->user()->id;
        $vehicle = Vehicle::where('admin_id', $adminId)->findOrFail($id);

        if (!$vehicle->tracking_token) {
            return response()->json([
                'message' => 'No tracking token found. Generate one first.',
                'vehicle_id' => $vehicle->id,
            ], 404);
        }

        return response()->json([
            'vehicle_id' => $vehicle->id,
            'vehicle_number' => $vehicle->vehicle_number,
            'tracking_token' => $vehicle->tracking_token,
            'generated_at' => $vehicle->token_generated_at,
        ]);
    }
}