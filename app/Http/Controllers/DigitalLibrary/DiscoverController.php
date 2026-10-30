<?php

namespace App\Http\Controllers\DigitalLibrary;

use App\Http\Controllers\Controller;
use App\Models\DigitalLibraryCategory;
use App\Models\DigitalLibraryTeacher;
use App\Services\DigitalLibraryAvailability;
use App\Services\DigitalLibrarySettings;
use Illuminate\View\View;

class DiscoverController extends Controller
{
    public function index(DigitalLibraryAvailability $availability): View
    {
        abort_unless(DigitalLibrarySettings::all()['enabled'] === true, 404);

        $series = $availability->publicSeries()->with(['teacher', 'category'])->withCount('items')->latest('published_at');

        return view('digital-library.discover', [
            'teachers' => DigitalLibraryTeacher::query()
                ->where('status', 'active')
                ->whereNotNull('verified_at')
                ->whereNotNull('public_handle')
                ->whereHas('series', fn ($query) => $query->whereIn('id', $availability->publicSeries()->select('id')))
                ->withCount(['series' => fn ($query) => $query->whereIn('id', $availability->publicSeries()->select('id'))])
                ->latest('verified_at')
                ->limit(8)
                ->get(),
            'featured' => (clone $series)->limit(6)->get(),
            'releases' => (clone $series)->limit(8)->get(),
            'categories' => DigitalLibraryCategory::query()
                ->where('enabled', true)
                ->whereHas('series', fn ($query) => $query->whereIn('id', $availability->publicSeries()->select('id')))
                ->orderBy('display_order')
                ->get(),
        ]);
    }

    public function search(\Illuminate\Http\Request $request, \App\Services\DigitalLibrarySearch $search): View
    {
        abort_unless(DigitalLibrarySettings::all()['enabled'] === true, 404);
        $term = trim((string) $request->query('q', ''));
        $results = $search->search($term);

        return view('digital-library.search', [
            'term' => $term,
            'teachers' => $results['teachers'],
            'series' => $results['series'],
            'teachings' => $results['teachings'],
        ]);
    }
}
