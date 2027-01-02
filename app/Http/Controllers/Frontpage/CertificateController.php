<?php

namespace App\Http\Controllers\Frontpage;

use App\Http\Controllers\Controller;
use App\Mail\CertificateMail;
use App\Models\Certificate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

class CertificateController extends Controller
{
    public function index(Request $request): View
    {
        $query = trim((string) $request->query('q', ''));
        $cleanQuery = trim(str_replace(['%', '_', '\\'], '', $query));
        $certificates = collect();

        if (mb_strlen($cleanQuery) >= 3) {
            $pattern = '%'.addcslashes($query, '%_\\').'%';

            $certificates = Certificate::query()
                ->with(['proker:id,name', 'template'])
                ->where(function ($q) use ($pattern): void {
                    $q->whereRaw("nim LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("recipient_name LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("recipient_role LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("institution LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("certificate_number LIKE ? ESCAPE '\\'", [$pattern])
                        ->orWhereRaw("title LIKE ? ESCAPE '\\'", [$pattern]);
                })
                ->latest('issued_at')
                ->latest('id')
                ->limit(30)
                ->get();
        }

        return view('frontpage.modules.certificates', compact('query', 'certificates'));
    }

    public function download(string $token): View|RedirectResponse
    {
        $certificate = Certificate::query()
            ->with(['proker:id,name', 'template'])
            ->where('public_token', $token)
            ->firstOrFail();

        if (! $certificate->usesTemplate() && $certificate->fileUrl()) {
            return redirect()->away($certificate->fileUrl());
        }

        return view('frontpage.modules.certificate-download', compact('certificate'));
    }

    public function sendEmail(Request $request, Certificate $certificate): RedirectResponse
    {
        if ($request->filled('website_hp')) {
            return redirect()->back()->with('error', 'Permintaan ditolak oleh sistem anti-spam.');
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ], [
            'email.required' => 'Alamat email tujuan wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
        ]);

        $expected = $certificate->expectedRecipientEmail();
        $normalizedEmail = strtolower(trim($validated['email']));

        if ($expected === null) {
            return redirect()->back()->with(
                'error',
                'Pengiriman email dinonaktifkan untuk sertifikat tanpa email terdaftar. Silakan unduh langsung file PNG/PDF atau hubungi panitia HIMATIF.'
            );
        }

        if ($normalizedEmail !== $expected) {
            return redirect()->back()->with(
                'error',
                'Alamat email tujuan harus sesuai dengan email terdaftar milik penerima sertifikat.'
            );
        }

        $throttleKey = 'cert-email:'.$certificate->id.':'.sha1($normalizedEmail);
        if (RateLimiter::tooManyAttempts($throttleKey, 3)) {
            return redirect()->back()->with(
                'error',
                'Terlalu banyak permintaan pengiriman email untuk sertifikat ini. Silakan tunggu beberapa menit.'
            );
        }
        RateLimiter::hit($throttleKey, 600);

        try {
            $certificate->loadMissing('template');
            Mail::to($normalizedEmail)->send(new CertificateMail($certificate));

            return redirect()->back()->with(
                'success',
                "E-Sertifikat \"{$certificate->title}\" berhasil dikirim ke {$normalizedEmail}."
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back()->with(
                'error',
                'Gagal mengirim email sertifikat. Silakan coba lagi atau hubungi panitia HIMATIF.'
            );
        }
    }
}
