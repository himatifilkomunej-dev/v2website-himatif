<?php

namespace App\Http\Controllers\Frontpage;

use App\Http\Controllers\Controller;
use App\Models\NimRecord;
use Illuminate\Http\Request;
use Illuminate\View\View;

class NimCheckerController extends Controller
{
    public function index(Request $request): View
    {
        $query = trim((string) $request->query('q', ''));
        $limit = max(8, min(24, (int) $request->query('limit', 8)));

        $cleanQuery = str_replace(['%', '_', '\\'], '', $query);
        $nims = collect();
        $hasMore = false;

        if (mb_strlen(trim($cleanQuery)) >= 4) {
            $escaped = addcslashes($query, '%_\\');
            $pattern = "%{$escaped}%";

            $baseQuery = NimRecord::query()
                ->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("nim LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("name LIKE ? ESCAPE '\\'", [$pattern]);
                })
                ->orderBy('nim');

            $total = (clone $baseQuery)->count();
            $nims = $baseQuery->limit($limit)->get();
            $hasMore = $total > $limit;
        }

        return view('frontpage.modules.nim-checker', compact('nims', 'query', 'limit', 'hasMore'));
    }
}
