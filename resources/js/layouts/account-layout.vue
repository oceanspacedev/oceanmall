<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { MailWarning } from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import AppPageHeader from '@/components/shop/app-page-header.vue';
import Container from '@/components/shop/container.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { cn } from '@/lib/utils';
import { dashboard, logout } from '@/routes';
import {
    addresses as accountAddresses,
    notifications as accountNotifications,
    orders as accountOrders,
} from '@/routes/account';
import * as profile from '@/routes/profile';
import * as security from '@/routes/security';
import * as verification from '@/routes/verification';

type NavItem = {
    href: string;
    label: string;
    match: (path: string) => boolean;
};

const page = usePage();

const path = computed(() => (page.url ?? '').split('?')[0] || '/');

const headerTitle = computed(() => {
    if (path.value.startsWith('/account/notifications')) {
        return 'Notifikasi';
    }

    if (path.value.startsWith('/account/orders')) {
        return 'Pesanan';
    }

    if (path.value.startsWith('/account/addresses')) {
        return 'Alamat';
    }

    if (path.value.startsWith('/settings/security')) {
        return 'Keamanan';
    }

    if (path.value.startsWith('/settings')) {
        return 'Profil';
    }

    return 'Akun';
});

const items = computed<NavItem[]>(() => [
    {
        href: dashboard.url(),
        label: 'Ringkasan',
        match: (p) => p === '/dashboard' || p === '/dashboard/',
    },
    {
        href: accountOrders.url(),
        label: 'Pesanan',
        match: (p) => p.startsWith('/account/orders'),
    },
    {
        href: accountNotifications.url(),
        label: 'Notifikasi',
        match: (p) => p.startsWith('/account/notifications'),
    },
    {
        href: accountAddresses.url(),
        label: 'Alamat',
        match: (p) => p.startsWith('/account/addresses'),
    },
    {
        href: profile.edit.url(),
        label: 'Profil',
        match: (p) => p.startsWith('/settings/profile'),
    },
    {
        href: security.edit.url(),
        label: 'Keamanan',
        match: (p) => p.startsWith('/settings/security'),
    },
]);

function isActive(item: NavItem): boolean {
    return item.match(path.value);
}

// The mobile chip strip scrolls sideways: bring the current page's chip into view,
// otherwise Profil / Keamanan sit half cut off at the right edge.
const chipStrip = ref<HTMLElement | null>(null);

function revealActiveChip(): void {
    const strip = chipStrip.value;
    const active = strip?.querySelector<HTMLElement>('[aria-current="page"]');

    if (!strip || !active) {
        return;
    }

    strip.scrollTo({
        left: active.offsetLeft - (strip.clientWidth - active.offsetWidth) / 2,
    });
}

onMounted(() => void nextTick(revealActiveChip));
watch(path, () => void nextTick(revealActiveChip));

// Verification proves the address for notifications; it never blocks buying.
const user = computed(
    () =>
        page.props.auth.user as {
            email?: string;
            email_verified_at?: string | null;
        } | null,
);
const unverifiedEmail = computed(() =>
    Boolean(user.value && !user.value.email_verified_at),
);
const resendingVerification = ref(false);
const verificationSent = ref(false);

function resendVerification(): void {
    router.post(
        verification.send.url(),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                resendingVerification.value = true;
            },
            onSuccess: () => {
                verificationSent.value = true;
            },
            onFinish: () => {
                resendingVerification.value = false;
            },
        },
    );
}

function onLogout(): void {
    router.post(logout.url());
}
</script>

<template>
    <AppPageHeader
        class="lg:hidden"
        :title="headerTitle"
        end-label="Keluar"
        end-tone="muted"
        max-width-class="max-w-7xl"
        @end-click="onLogout"
    />

    <Container class="py-4 lg:py-10">
        <div class="grid grid-cols-1 lg:grid-cols-5 lg:gap-x-12">
            <aside class="lg:col-span-1">
                <div class="mb-4 hidden items-center justify-between lg:flex">
                    <h2
                        class="text-lg font-semibold tracking-tight text-foreground"
                    >
                        Akun saya
                    </h2>
                </div>

                <!-- Mobile chips -->
                <nav
                    ref="chipStrip"
                    role="navigation"
                    class="relative mb-3 flex [scrollbar-width:none] gap-1 overflow-x-auto lg:hidden [&::-webkit-scrollbar]:hidden"
                    aria-label="Menu akun"
                >
                    <Link
                        v-for="item in items"
                        :key="item.href"
                        :href="item.href"
                        :aria-current="isActive(item) ? 'page' : undefined"
                        :class="
                            cn(
                                'shrink-0 rounded-full px-3 py-1.5 text-[12px] font-semibold transition',
                                isActive(item)
                                    ? 'bg-primary text-primary-foreground'
                                    : 'bg-muted text-muted-foreground',
                            )
                        "
                    >
                        {{ item.label }}
                    </Link>
                </nav>

                <!-- Desktop sidebar -->
                <nav
                    role="navigation"
                    class="mt-1 hidden flex-col gap-1 lg:flex"
                    aria-label="Menu akun"
                >
                    <Link
                        v-for="item in items"
                        :key="`d-${item.href}`"
                        :href="item.href"
                        :class="
                            cn(
                                'rounded-md px-3 py-2 text-sm transition',
                                isActive(item)
                                    ? 'bg-muted font-semibold text-primary'
                                    : 'text-muted-foreground hover:bg-muted',
                            )
                        "
                    >
                        {{ item.label }}
                    </Link>

                    <Separator class="my-2" />

                    <Button
                        type="button"
                        variant="ghost"
                        class="justify-start px-3 text-destructive hover:bg-destructive/10 hover:text-destructive"
                        @click="onLogout"
                    >
                        Keluar
                    </Button>
                </nav>
            </aside>

            <div class="lg:col-span-4">
                <div class="mb-4 hidden items-center justify-between lg:flex">
                    <h1
                        class="text-lg font-semibold tracking-tight text-foreground"
                    >
                        {{ headerTitle }}
                    </h1>
                </div>
                <div
                    v-if="unverifiedEmail"
                    class="mb-5 flex flex-col gap-3 rounded-lg border border-[var(--om-warning)]/25 bg-[var(--om-warning-soft)]/70 p-4 sm:flex-row sm:items-center sm:justify-between"
                >
                    <div class="flex items-start gap-3">
                        <MailWarning
                            class="mt-0.5 size-[18px] shrink-0 text-[var(--om-warning)]"
                            :stroke-width="1.75"
                            aria-hidden="true"
                        />
                        <div class="min-w-0">
                            <p
                                class="text-[13px] font-semibold text-foreground"
                            >
                                Email belum terverifikasi
                            </p>
                            <p
                                class="mt-0.5 text-xs leading-relaxed text-foreground/75"
                            >
                                Verifikasi
                                <span class="font-medium text-foreground">{{
                                    user?.email
                                }}</span>
                                agar info pesanan dan notifikasi masuk ke alamat
                                yang valid. Kamu tetap bisa belanja dan checkout
                                tanpa menunggu verifikasi.
                            </p>
                            <p
                                v-if="verificationSent"
                                class="mt-1.5 text-xs font-medium text-[var(--om-success)]"
                            >
                                Tautan verifikasi baru sudah dikirim ke emailmu.
                            </p>
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="resendingVerification"
                        class="h-9 shrink-0 self-start border-[var(--om-warning)]/30 bg-card px-3 text-xs font-semibold text-primary hover:bg-accent sm:self-center"
                        @click="resendVerification"
                    >
                        {{
                            resendingVerification
                                ? 'Mengirim…'
                                : 'Kirim ulang verifikasi'
                        }}
                    </Button>
                </div>
                <slot />
            </div>
        </div>
    </Container>
</template>
