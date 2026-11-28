<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class ContactController extends Controller
{
    /**
     * Show contact page.
     */
    public function index()
    {
        return view('pages.public.contact');
    }

    /**
     * Handle contact form submission.
     */
    public function send(Request $request)
    {
        // Rate limiting: max 3 messages per hour per IP
        $key = 'contact-form:' . $request->ip();
        
        if (RateLimiter::tooManyAttempts($key, 3)) {
            $seconds = RateLimiter::availableIn($key);
            return back()->with('error', "Trop de messages envoyés. Réessayez dans {$seconds} secondes.");
        }

        // E-mail facultatif : il faut au moins un e-mail ou un numéro WhatsApp pour répondre
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'nullable|required_without:whatsapp|email|max:255',
            'whatsapp' => ['nullable', 'required_without:email', 'string', 'max:30', 'regex:/^\+?[0-9\s().-]{8,30}$/'],
            'subject' => 'required|string|max:200',
            'message' => 'required|string|min:20|max:2000',
            'type' => 'required|in:general,support,partnership,demo',
        ], [
            'name.required' => 'Veuillez entrer votre nom.',
            'email.required_without' => 'Indiquez un e-mail ou un numéro WhatsApp pour qu\'on puisse vous répondre.',
            'whatsapp.required_without' => 'Indiquez un numéro WhatsApp ou un e-mail pour qu\'on puisse vous répondre.',
            'whatsapp.regex' => 'Veuillez entrer un numéro WhatsApp valide.',
            'email.email' => 'Veuillez entrer un email valide.',
            'subject.required' => 'Veuillez entrer un sujet.',
            'message.required' => 'Veuillez entrer votre message.',
            'message.min' => 'Votre message doit contenir au moins 20 caractères.',
            'type.required' => 'Veuillez sélectionner un type de demande.',
        ]);

        RateLimiter::hit($key, 3600); // 1 hour

        $contactEmail = self::contactEmail();

        try {
            // Send email
            Mail::send('emails.contact', [
                'data' => $validated,
            ], function ($message) use ($validated, $contactEmail) {
                $message->to($contactEmail)
                    ->subject('[MenuPro Contact] ' . $validated['subject']);
                if (!empty($validated['email'])) {
                    $message->replyTo($validated['email'], $validated['name']);
                }
            });

            // Meta Pixel : Lead seulement quand l'e-mail est réellement parti
            \App\Support\MetaPixel::flash('Lead', ['content_name' => 'Contact', 'content_category' => $validated['type']]);

            return back()->with('success', 'Votre message a été envoyé avec succès. Nous vous répondrons dans les plus brefs délais.');
        } catch (\Exception $e) {
            \Log::error('Contact form error: ' . $e->getMessage());
            return back()->with('error', 'Une erreur est survenue lors de l\'envoi du message. Veuillez réessayer.')->withInput();
        }
    }

    /**
     * Adresse de contact publique (affichée sur /contact, destinataire du formulaire).
     * Réglage super admin « contact_email », sauf valeur vide ou d'exemple (hello@example.com…),
     * sinon CONTACT_EMAIL (défaut contact@menupro.ci).
     */
    public static function contactEmail(): string
    {
        $fallback = (string) config('support.contact_email', 'contact@menupro.ci');

        try {
            $email = trim((string) SystemSetting::get('contact_email', ''));
        } catch (\Throwable $e) {
            return $fallback;
        }

        $isPlaceholder = $email === ''
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || preg_match('/@(example\.(com|org|net)|exemple\.com|test\.com|localhost)$/i', $email);

        return $isPlaceholder ? $fallback : $email;
    }
}
