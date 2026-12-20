<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnnouncementRequest;
use App\Models\Announcement;
use Illuminate\Http\Response;

class AnnouncementController extends Controller
{
    /** Belépett felhasználóknak: a ma érvényes közlemények (főoldal, rendelés oldal). */
    public function active()
    {
        return response()->json(
            Announcement::active()->orderBy('starts_on')->orderBy('id')->get()
        );
    }

    /** Admin: az összes közlemény, a legújabb kezdésűek elöl. */
    public function index()
    {
        return response()->json(
            Announcement::orderByDesc('starts_on')->orderByDesc('id')->get()
        );
    }

    public function store(AnnouncementRequest $request)
    {
        $announcement = Announcement::create($request->validated());

        return response()->json($announcement, Response::HTTP_CREATED);
    }

    public function update(AnnouncementRequest $request, Announcement $announcement)
    {
        $announcement->update($request->validated());

        return response()->json($announcement);
    }

    public function destroy(Announcement $announcement)
    {
        $announcement->delete();

        return response()->noContent();
    }
}
