<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Enums\JekoSubMerchantStatus;
use App\Http\Controllers\Controller;
use App\Jobs\IntegrateJekoSubMerchantJob;
use App\Models\JekoSubMerchant;
use App\Notifications\JekoIntegrationApprovedNotification;
use App\Notifications\JekoIntegrationRejectedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class JekoSubMerchantController extends Controller
{
    public function index(Request $request): View
    {
        $query = JekoSubMerchant::with(['restaurant', 'restaurant.owner', 'approver'])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('legal_name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhereHas('restaurant', fn ($r) => $r->where('name', 'like', "%{$search}%"));
            });
        }

        $subMerchants = $query->paginate(20)->withQueryString();

        $stats = [
            'total'      => JekoSubMerchant::count(),
            'pending'    => JekoSubMerchant::where('status', JekoSubMerchantStatus::PENDING)->count(),
            'approved'   => JekoSubMerchant::where('status', JekoSubMerchantStatus::APPROVED)->count(),
            'integrated' => JekoSubMerchant::where('status', JekoSubMerchantStatus::INTEGRATED)->count(),
            'rejected'   => JekoSubMerchant::where('status', JekoSubMerchantStatus::REJECTED)->count(),
        ];

        return view('admin.jeko.pending-requests', compact('subMerchants', 'stats'));
    }

    public function show(JekoSubMerchant $jekoSubMerchant): View
    {
        $jekoSubMerchant->load(['restaurant', 'restaurant.owner', 'approver']);

        return view('admin.jeko.show', compact('jekoSubMerchant'));
    }

    public function approve(Request $request, JekoSubMerchant $jekoSubMerchant): RedirectResponse
    {
        // Jèko refuse la création du compte sans le KYC niveau 0 complet (422 depuis novembre 2026)
        if ($missing = $jekoSubMerchant->missingKyc()) {
            return back()->with('error', 'Dossier Jèko incomplet : le commerce doit d\'abord compléter ' . implode(', ', $missing) . ' (Tableau de bord → Paiements Jeko).');
        }

        $fresh = null;
        DB::transaction(function () use ($jekoSubMerchant, &$fresh) {
            $fresh = JekoSubMerchant::lockForUpdate()->findOrFail($jekoSubMerchant->id);

            if (!$fresh->isPending()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    back()->with('error', 'Cette demande n\'est plus en attente de validation.')
                );
            }

            $fresh->update([
                'status'      => JekoSubMerchantStatus::APPROVED,
                'approved_by' => auth()->id(),
                'approved_at' => now(),
            ]);

            $restaurant = $fresh->restaurant;
            if ($restaurant && $restaurant->owner) {
                $restaurant->owner->notify(new JekoIntegrationApprovedNotification($restaurant));
            }
        });

        if ($fresh && $fresh->status === JekoSubMerchantStatus::APPROVED) {
            try {
                IntegrateJekoSubMerchantJob::dispatchSync($fresh);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::channel('payments')->error('IntegrateJekoSubMerchantJob sync failed', [
                    'sub_merchant_id' => $fresh->id,
                    'error'           => $e->getMessage(),
                ]);
                return back()->with('error', 'Approuvé mais l\'intégration Jeko a échoué : ' . $e->getMessage());
            }
        }

        return back()->with('success', 'Demande approuvée et intégration Jeko effectuée.');
    }

    /** Relance l'intégration d'une demande approuvée restée sans compte Jèko. */
    public function retry(JekoSubMerchant $jekoSubMerchant): RedirectResponse
    {
        if (!$jekoSubMerchant->isApproved()) {
            return back()->with('error', 'Seule une demande « Approuvé » peut être relancée.');
        }
        if ($missing = $jekoSubMerchant->missingKyc()) {
            return back()->with('error', 'Dossier Jèko incomplet : ' . implode(', ', $missing) . '.');
        }

        try {
            IntegrateJekoSubMerchantJob::dispatchSync($jekoSubMerchant);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::channel('payments')->error('IntegrateJekoSubMerchantJob retry failed', [
                'sub_merchant_id' => $jekoSubMerchant->id,
                'error'           => $e->getMessage(),
            ]);

            return back()->with('error', 'Intégration Jeko refusée : ' . $e->getMessage());
        }

        return back()->with('success', 'Intégration Jeko effectuée : le commerce peut encaisser.');
    }

    public function reject(Request $request, JekoSubMerchant $jekoSubMerchant): RedirectResponse
    {
        $validated = $request->validate([
            'rejected_reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($jekoSubMerchant, $validated) {
            $fresh = JekoSubMerchant::lockForUpdate()->findOrFail($jekoSubMerchant->id);

            if (!$fresh->isPending()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    back()->with('error', 'Cette demande n\'est plus en attente de validation.')
                );
            }

            $fresh->update([
                'status'          => JekoSubMerchantStatus::REJECTED,
                'rejected_reason' => $validated['rejected_reason'],
            ]);

            $restaurant = $fresh->restaurant;
            if ($restaurant && $restaurant->owner) {
                $restaurant->owner->notify(new JekoIntegrationRejectedNotification($restaurant, $validated['rejected_reason']));
            }
        });

        return back()->with('success', 'Demande rejetée. Le propriétaire a été notifié.');
    }
}
