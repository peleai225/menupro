import './bootstrap';
import Chart from 'chart.js/auto';
window.Chart = Chart;

// Wait for Livewire's Alpine to be available, then register our custom components
document.addEventListener('alpine:init', () => {
    // Alpine.js Global Data
    Alpine.data('dropdown', () => ({
        open: false,
        toggle() {
            this.open = !this.open;
        },
        close() {
            this.open = false;
        }
    }));

    Alpine.data('modal', () => ({
        show: false,
        open() {
            this.show = true;
            document.body.style.overflow = 'hidden';
        },
        close() {
            this.show = false;
            document.body.style.overflow = '';
        }
    }));

    Alpine.data('sidebar', () => ({
        expanded: localStorage.getItem('sidebar_expanded') !== 'false',
        mobileOpen: false,
        saIsDark: localStorage.getItem('sa-dark') === '1',
        toggle() {
            this.expanded = !this.expanded;
            localStorage.setItem('sidebar_expanded', this.expanded);
        },
        toggleMobile() {
            this.mobileOpen = !this.mobileOpen;
        },
        toggleDark() {
            this.saIsDark = !this.saIsDark;
            localStorage.setItem('sa-dark', this.saIsDark ? '1' : '0');
        }
    }));

    Alpine.data('cart', () => ({
        items: [],
        open: false,
        
        init() {
            const saved = localStorage.getItem('menupro_cart');
            if (saved) {
                this.items = JSON.parse(saved);
            }
        },
        
        add(item) {
            const existing = this.items.find(i => i.id === item.id);
            if (existing) {
                existing.quantity++;
            } else {
                this.items.push({ ...item, quantity: 1 });
            }
            this.save();
            this.open = true;
        },
        
        remove(id) {
            this.items = this.items.filter(i => i.id !== id);
            this.save();
        },
        
        updateQuantity(id, quantity) {
            const item = this.items.find(i => i.id === id);
            if (item) {
                if (quantity <= 0) {
                    this.remove(id);
                } else {
                    item.quantity = quantity;
                    this.save();
                }
            }
        },
        
        clear() {
            this.items = [];
            this.save();
        },
        
        save() {
            localStorage.setItem('menupro_cart', JSON.stringify(this.items));
        },
        
        get total() {
            return this.items.reduce((sum, item) => sum + (item.price * item.quantity), 0);
        },
        
        get count() {
            return this.items.reduce((sum, item) => sum + item.quantity, 0);
        },
        
        toggle() {
            this.open = !this.open;
        }
    }));

    Alpine.data('cookieConsent', () => ({
        showBanner: false,
        cookieName: 'menupro_cookie_consent',
        cookieExpiryDays: 365,

        init() {
            const consent = this.getConsent();
            if (!consent) {
                this.showBanner = true;
            }
        },

        getConsent() {
            const value = document.cookie
                .split('; ')
                .find(row => row.startsWith(this.cookieName + '='));
            return value ? decodeURIComponent(value.split('=')[1]) : null;
        },

        setCookie(value) {
            const date = new Date();
            date.setTime(date.getTime() + (this.cookieExpiryDays * 24 * 60 * 60 * 1000));
            document.cookie = `${this.cookieName}=${encodeURIComponent(value)}; expires=${date.toUTCString()}; path=/; SameSite=Lax`;
        },

        accept() {
            this.setCookie('accepted');
            this.showBanner = false;
        },

        decline() {
            this.setCookie('essential_only');
            this.showBanner = false;
        }
    }));

    // PWA Install Banner (admin/marketing layout — simple 5s delay)
    Alpine.data('pwaInstall', () => ({
        showBanner: false,
        deferredPrompt: null,

        init() {
            if (window.matchMedia('(display-mode: standalone)').matches) return;
            if (localStorage.getItem('pwa_dismissed') &&
                Date.now() - parseInt(localStorage.getItem('pwa_dismissed')) < 7 * 24 * 3600 * 1000) return;

            window.addEventListener('beforeinstallprompt', (e) => {
                e.preventDefault();
                this.deferredPrompt = e;
                setTimeout(() => { this.showBanner = true; }, 5000);
            });

            const isIos = /iphone|ipad|ipod/.test(navigator.userAgent.toLowerCase());
            const isStandalone = window.navigator.standalone === true;
            if (isIos && !isStandalone) {
                setTimeout(() => { this.showBanner = true; }, 5000);
            }
        },

        async install() {
            if (this.deferredPrompt) {
                this.deferredPrompt.prompt();
                const { outcome } = await this.deferredPrompt.userChoice;
                if (outcome === 'accepted') this.showBanner = false;
                this.deferredPrompt = null;
            } else {
                alert('Pour installer MenuPro :\n1. Appuyez sur le bouton Partager (↑)\n2. Sélectionnez « Sur l\'écran d\'accueil »');
                this.dismiss();
            }
        },

        dismiss() {
            this.showBanner = false;
            localStorage.setItem('pwa_dismissed', Date.now().toString());
        }
    }));

    // Smart PWA Install (restaurant-public layout — triggers on engagement)
    Alpine.data('pwaSmartInstall', () => ({
        showBanner: false,
        deferredPrompt: null,
        restaurantName: '',

        init() {
            if (window.matchMedia('(display-mode: standalone)').matches) return;
            if (window.navigator.standalone === true) return;

            const dismissed = localStorage.getItem('pwa_smart_dismissed');
            if (dismissed && Date.now() - parseInt(dismissed) < 14 * 24 * 3600 * 1000) return;

            this.restaurantName = this.$el.dataset.restaurant || '';

            window.addEventListener('beforeinstallprompt', (e) => {
                e.preventDefault();
                this.deferredPrompt = e;
                this._checkTrigger();
            });

            const isIos = /iphone|ipad|ipod/.test(navigator.userAgent.toLowerCase());
            if (isIos) this._checkTrigger();

            document.addEventListener('cart-updated', () => this._onEngagement());
            window.addEventListener('livewire:navigated', () => this._trackVisit());
            this._trackVisit();
        },

        _trackVisit() {
            const key = 'pwa_visits_' + (this.restaurantName || 'global');
            const count = parseInt(localStorage.getItem(key) || '0') + 1;
            localStorage.setItem(key, count.toString());
            if (count >= 2) this._onEngagement();
        },

        _onEngagement() {
            if (this.showBanner) return;
            const isIos = /iphone|ipad|ipod/.test(navigator.userAgent.toLowerCase());
            if (this.deferredPrompt || isIos) {
                setTimeout(() => { this.showBanner = true; }, 800);
            }
        },

        _checkTrigger() {
            const key = 'pwa_visits_' + (this.restaurantName || 'global');
            if (parseInt(localStorage.getItem(key) || '0') >= 2) {
                this._onEngagement();
            }
        },

        async install() {
            if (this.deferredPrompt) {
                this.deferredPrompt.prompt();
                const { outcome } = await this.deferredPrompt.userChoice;
                if (outcome === 'accepted') this.showBanner = false;
                this.deferredPrompt = null;
            } else {
                alert('Pour installer :\n1. Appuyez sur le bouton Partager (↑)\n2. « Sur l\'écran d\'accueil »');
                this.dismiss();
            }
        },

        dismiss() {
            this.showBanner = false;
            localStorage.setItem('pwa_smart_dismissed', Date.now().toString());
        }
    }));

    Alpine.data('notification', () => ({
        show: false,
        message: '',
        type: 'success',
        timeout: null,
        
        notify(message, type = 'success', duration = 3000) {
            this.message = message;
            this.type = type;
            this.show = true;
            
            if (this.timeout) {
                clearTimeout(this.timeout);
            }
            
            this.timeout = setTimeout(() => {
                this.show = false;
            }, duration);
        },
        
        close() {
            this.show = false;
        }
    }));

    // Super Admin: cloche notifications (liste + marquer lu)
    Alpine.data('notificationBell', () => ({
        open: false,
        loading: false,
        items: [],
        unreadCount: 0,
        badgesUrl: window.__superAdminBadgesUrl || '',
        init() {
            this.badgesUrl = window.__superAdminBadgesUrl || '';
            if (this.badgesUrl) this.fetchBadges();
        },
        async loadNotifications() {
            this.loading = true;
            try {
                const url = this.badgesUrl.replace('sidebar-badges', 'notifications');
                const r = await fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                });
                const data = await r.json();
                this.items = data.notifications || [];
                if (this.unreadCount > 0) {
                    const markUrl = this.badgesUrl.replace('sidebar-badges', 'notifications/mark-read');
                    await fetch(markUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '', 'X-Requested-With': 'XMLHttpRequest' }
                    });
                }
                await this.fetchBadges();
            } catch (e) {
                console.error('Notifications load error', e);
            }
            this.loading = false;
        },
        async fetchBadges() {
            if (!this.badgesUrl) return;
            try {
                const r = await fetch(this.badgesUrl, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                const data = await r.json();
                this.unreadCount = data.unread_notifications ?? 0;
            } catch (_) {}
        },
        formatDate(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            const now = new Date();
            const diff = (now - d) / 60000;
            if (diff < 1) return 'À l\'instant';
            if (diff < 60) return `Il y a ${Math.floor(diff)} min`;
            if (diff < 1440) return `Il y a ${Math.floor(diff/60)} h`;
            return d.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        }
    }));
});

// Livewire event listeners
document.addEventListener('livewire:init', () => {
    Livewire.on('notify', (event) => {
        // Dispatch to Alpine notification component
        window.dispatchEvent(new CustomEvent('notify', { 
            detail: { 
                message: event.message, 
                type: event.type || 'success' 
            } 
        }));
    });
    
    Livewire.on('cart-updated', () => {
        // Refresh cart data
        window.dispatchEvent(new CustomEvent('cart-updated'));
    });
});

// Smooth scroll for anchor links
document.querySelectorAll('a[href^="#"]').forEach(anchor => {
    anchor.addEventListener('click', function (e) {
        e.preventDefault();
        const target = document.querySelector(this.getAttribute('href'));
        if (target) {
            target.scrollIntoView({
                behavior: 'smooth'
            });
        }
    });
});

// Format currency helper
window.formatCurrency = (amount, currency = 'XOF') => {
    return new Intl.NumberFormat('fr-CI', {
        style: 'currency',
        currency: currency,
        minimumFractionDigits: 0
    }).format(amount);
};

// Format date helper
window.formatDate = (date) => {
    return new Intl.DateTimeFormat('fr-CI', {
        dateStyle: 'long',
        timeStyle: 'short'
    }).format(new Date(date));
};

// Meta Pixel — sans effet si le pixel n'est pas chargé (pas de consentement, désactivé)
// ou si l'événement est décoché dans Super admin → Paramètres (window.MenuProPixel.allowed).
window.fbTrack = (event, data = {}) => {
    const allowed = window.MenuProPixel?.allowed;
    if (typeof fbq === 'function' && (!allowed || allowed.includes(event))) {
        fbq('track', event, data);
    }
};

// Événements Livewire (CompleteRegistration et Lead sont envoyés côté serveur : App\Support\MetaPixel)
document.addEventListener('livewire:init', () => {
    // Checkout initiated
    Livewire.on('checkout-initiated', (data) => {
        fbTrack('InitiateCheckout', {
            content_type: 'product',
            currency: 'XOF',
            value: data?.total || 0
        });
    });

    // Order paid (Purchase)
    Livewire.on('order-paid', (data) => {
        fbTrack('Purchase', {
            content_type: 'product',
            currency: 'XOF',
            value: data?.total || 0
        });
    });

    // Cart updated (AddToCart)
    Livewire.on('item-added-to-cart', (data) => {
        fbTrack('AddToCart', {
            content_name: data?.name || '',
            content_type: 'product',
            currency: 'XOF',
            value: data?.price || 0
        });
    });
});

import { initFcm, pushAvailable, pushPermission } from './firebase-messaging.js';
import { isIos, isStandalone } from './pwa.js';

// Utilisateur connecté ayant déjà autorisé les notifications : on rafraîchit son token sans rien demander
if (pushAvailable() && pushPermission() === 'granted') {
    initFcm().catch(() => {});
}

// Compteur sur l'icône de l'application (posé par /sw.js à la réception d'un push) : effacé
// dès que l'utilisateur revient sur son espace (les éléments en attente y sont visibles).
const BACK_OFFICE_PATHS = ['/dashboard', '/admin', '/crm', '/commando'];
function clearAppBadgeOnBackOffice() {
    if (document.visibilityState !== 'visible' || !('clearAppBadge' in navigator)) return;
    if (!BACK_OFFICE_PATHS.some((path) => window.location.pathname.startsWith(path))) return;
    try {
        navigator.clearAppBadge().catch(() => {});
    } catch {
        // API Badging non supportée
    }
}
document.addEventListener('visibilitychange', clearAppBadgeOnBackOffice);
clearAppBadgeOnBackOffice();

// Bandeau « Activer les notifications » (tableau de bord restaurant) : la demande de permission
// doit venir d'un clic, sinon Safari/Chrome la bloquent.
window.pushOptin = () => ({
    visible: pushAvailable() && pushPermission() === 'default',
    denied: pushAvailable() && pushPermission() === 'denied',
    // iPhone/iPad : les notifications web n'existent que dans l'appli installée sur l'écran d'accueil
    iosInstall: isIos() && !isStandalone(),
    loading: false,
    async enable() {
        this.loading = true;
        try {
            await initFcm(true);
        } catch (e) {
            console.warn('[FCM] activation impossible', e);
        }
        this.loading = false;
        this.visible = pushPermission() === 'default';
        this.denied = pushPermission() === 'denied';
    },
});
