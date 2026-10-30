<?php

namespace App\Http\Controllers;

use App\Enums\EventAccess;
use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Recording;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DiscoverController extends Controller
{
    public function index(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));

        $live = Event::query()
            ->with(['organization', 'stream'])
            ->where('status', EventStatus::Live)
            ->where('access', EventAccess::Public)
            ->whereHas('organization', fn ($org) => $org->where('is_public', true))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('title', 'like', '%'.$q.'%')
                        ->orWhere('description', 'like', '%'.$q.'%')
                        ->orWhereHas('organization', fn ($org) => $org->where('name', 'like', '%'.$q.'%'));
                });
            })
            ->latest('started_at')
            ->limit(24)
            ->get();

        $upcoming = Event::query()
            ->with('organization')
            ->where('status', EventStatus::Scheduled)
            ->where('access', EventAccess::Public)
            ->whereHas('organization', fn ($org) => $org->where('is_public', true))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('title', 'like', '%'.$q.'%')
                        ->orWhereHas('organization', fn ($org) => $org->where('name', 'like', '%'.$q.'%'));
                });
            })
            ->where(function ($query) {
                $query->whereNull('scheduled_at')
                    ->orWhere('scheduled_at', '>=', now()->subHours(2));
            })
            ->orderBy('scheduled_at')
            ->limit(12)
            ->get();

        $recordingCounts = Recording::query()
            ->where('recordings.is_public', true)
            ->join('streams', 'streams.id', '=', 'recordings.stream_id')
            ->join('organizations', 'organizations.id', '=', 'streams.organization_id')
            ->where('organizations.is_public', true)
            ->groupBy('organizations.id')
            ->select('organizations.id', DB::raw('count(*) as podcasts_count'))
            ->pluck('podcasts_count', 'id');

        $featuredShows = Organization::query()
            ->whereIn('id', $recordingCounts->keys())
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->get()
            ->map(function (Organization $org) use ($recordingCounts) {
                $org->setAttribute('podcasts_count', (int) $recordingCounts->get($org->id, 0));

                return $org;
            })
            ->sortByDesc('podcasts_count')
            ->take(8)
            ->values();

        $recentRecordings = Recording::query()
            ->where('recordings.is_public', true)
            ->whereHas('stream.organization', fn ($org) => $org->where('is_public', true))
            ->with(['stream.organization', 'event'])
            ->orderedForArchive()
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('recordings.title', 'like', '%'.$q.'%')
                        ->orWhereHas('event', fn ($e) => $e->where('title', 'like', '%'.$q.'%'))
                        ->orWhereHas('stream.organization', fn ($o) => $o->where('name', 'like', '%'.$q.'%'));
                });
            })
            ->limit(6)
            ->get();

        return view('discover', compact('live', 'upcoming', 'featuredShows', 'recentRecordings', 'q'));
    }
}
