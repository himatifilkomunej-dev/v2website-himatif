<?php

namespace App\Http\Controllers\Dashboard\Admin;

use App\Enums\StudentStatus;
use App\Http\Controllers\Controller;
use App\Models\NimRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class NimRecordController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $statusFilter = (string) $request->query('status', '');
        $angkatanFilter = trim((string) $request->query('angkatan', ''));
        $perPage = (int) $request->query('per_page', 25);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 25;
        }

        $records = NimRecord::query()
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($sub) use ($pattern): void {
                    $sub->whereRaw("nim LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("name LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("angkatan LIKE ? ESCAPE '\\'", [$pattern]);
                });
            })
            ->when($statusFilter !== '', fn ($q) => $q->where('status', $statusFilter))
            ->when($angkatanFilter !== '', fn ($q) => $q->where('angkatan', $angkatanFilter))
            ->orderBy('nim')
            ->paginate($perPage)
            ->withQueryString();

        $statuses = StudentStatus::cases();
        $angkatans = NimRecord::query()
            ->whereNotNull('angkatan')
            ->where('angkatan', '!=', '')
            ->distinct()
            ->orderByDesc('angkatan')
            ->pluck('angkatan');

        return view('dashboard.admin.nim-records.index', compact(
            'records',
            'statuses',
            'angkatans',
            'search',
            'statusFilter',
            'angkatanFilter',
            'perPage'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'nim' => ['required', 'string', 'regex:/^[0-9A-Za-z]{6,20}$/'],
            'name' => ['required', 'string', 'max:255'],
            'angkatan' => ['required', 'string', 'max:16'],
            'status' => ['required', Rule::enum(StudentStatus::class)],
        ], [
            'nim.regex' => 'Format NIM hanya boleh berisi 6 sampai 20 huruf atau angka tanpa spasi/simbol.',
        ]);

        NimRecord::query()->updateOrCreate(
            ['nim' => trim($validated['nim'])],
            [
                'name' => trim($validated['name']),
                'angkatan' => trim($validated['angkatan']),
                'status' => $validated['status'],
            ]
        );

        return redirect()->route('dashboard.admin.nim-records.index')->with([
            'type' => 'success',
            'message' => "Data NIM {$validated['nim']} berhasil disimpan.",
        ]);
    }

    public function importCsv(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:4096'],
        ]);

        $content = file_get_contents($request->file('file')->getRealPath()) ?: '';
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $imported = 0;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $delimiter = str_contains($line, ';') ? ';' : ',';
            $cols = str_getcsv($line, $delimiter);

            $nim = trim((string) ($cols[0] ?? ''));
            $name = trim((string) ($cols[1] ?? ''));
            $angkatan = trim((string) ($cols[2] ?? ''));
            $rawStatus = trim((string) ($cols[3] ?? 'Aktif'));

            if ($nim === '' || strtolower($nim) === 'nim' || $name === '' || ! preg_match('/^[0-9A-Za-z]{6,20}$/', $nim)) {
                continue;
            }

            $status = StudentStatus::tryFrom($rawStatus) ?? StudentStatus::Aktif;

            NimRecord::query()->updateOrCreate(
                ['nim' => $nim],
                [
                    'name' => $name,
                    'angkatan' => $angkatan !== '' ? $angkatan : ('20'.substr($nim, 0, 2)),
                    'status' => $status,
                ]
            );
            $imported++;
        }

        return redirect()->route('dashboard.admin.nim-records.index')->with([
            'type' => 'success',
            'message' => "{$imported} data NIM berhasil diimpor.",
        ]);
    }

    public function updateStatus(Request $request, NimRecord $nimRecord): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(StudentStatus::class)],
        ]);

        $nimRecord->update([
            'status' => $validated['status'],
        ]);

        $message = "Status {$nimRecord->name} ({$nimRecord->nim}) diubah menjadi {$validated['status']}.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'id' => $nimRecord->id,
                'status' => $validated['status'],
                'message' => $message,
            ]);
        }

        return back()->with([
            'type' => 'success',
            'message' => $message,
        ]);
    }

    public function bulkUpdateStatus(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:nim_records,id'],
            'status' => ['required', Rule::enum(StudentStatus::class)],
        ], [
            'ids.required' => 'Pilih minimal 1 data NIM terlebih dahulu.',
            'ids.min' => 'Pilih minimal 1 data NIM terlebih dahulu.',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $updated = NimRecord::query()
            ->whereIn('id', $ids)
            ->update(['status' => $validated['status']]);

        return back()->with([
            'type' => 'success',
            'message' => "{$updated} data NIM berhasil diubah statusnya menjadi {$validated['status']}.",
        ]);
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:nim_records,id'],
        ], [
            'ids.required' => 'Pilih minimal 1 data NIM terlebih dahulu.',
            'ids.min' => 'Pilih minimal 1 data NIM terlebih dahulu.',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $deleted = NimRecord::query()
            ->whereIn('id', $ids)
            ->delete();

        return back()->with([
            'type' => 'success',
            'message' => "{$deleted} data NIM berhasil dihapus.",
        ]);
    }

    public function destroy(NimRecord $nimRecord): RedirectResponse
    {
        $nimRecord->delete();

        return back()->with([
            'type' => 'success',
            'message' => 'Data NIM berhasil dihapus.',
        ]);
    }
}
