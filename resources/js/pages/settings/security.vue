<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { computed, onUnmounted, ref } from 'vue';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import AuthPasswordField from '@/components/auth/auth-password-field.vue';
import AuthSubmitButton from '@/components/auth/auth-submit-button.vue';
import TwoFactorRecoveryCodes from '@/components/two-factor-recovery-codes.vue';
import TwoFactorSetupModal from '@/components/two-factor-setup-modal.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { edit } from '@/routes/security';
import { disable, enable } from '@/routes/two-factor';

type Props = {
    canManageTwoFactor?: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
    passwordRules: string;
};

const props = withDefaults(defineProps<Props>(), {
    canManageTwoFactor: false,
    requiresConfirmation: false,
    twoFactorEnabled: false,
});

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Keamanan',
                href: edit(),
            },
        ],
    },
});

const { hasSetupData, clearTwoFactorAuthData } = useTwoFactorAuth();
const showSetupModal = ref<boolean>(false);

const currentPassword = ref('');
const password = ref('');
const passwordConfirmation = ref('');

const canSubmitPassword = computed(
    () =>
        currentPassword.value.length > 0 &&
        password.value.length > 0 &&
        passwordConfirmation.value.length > 0,
);

function resetPasswordFields(): void {
    currentPassword.value = '';
    password.value = '';
    passwordConfirmation.value = '';
}

onUnmounted(() => clearTwoFactorAuthData());
</script>

<template>
    <Head title="Keamanan" />

    <div class="flex max-w-2xl flex-col">
        <section aria-labelledby="password-heading" class="flex flex-col gap-4">
            <div class="flex flex-col gap-1">
                <h2
                    id="password-heading"
                    class="text-base font-semibold text-foreground"
                >
                    Ubah kata sandi
                </h2>
                <p class="text-sm text-muted-foreground">
                    Pakai kata sandi yang kuat dan belum pernah kamu pakai di
                    tempat lain.
                </p>
            </div>

            <Form
                v-bind="SecurityController.update.form()"
                :options="{
                    preserveScroll: true,
                }"
                reset-on-success
                :reset-on-error="[
                    'password',
                    'password_confirmation',
                    'current_password',
                ]"
                class="flex flex-col gap-4"
                v-slot="{ errors, processing }"
                @success="resetPasswordFields"
            >
                <AuthPasswordField
                    id="current_password"
                    v-model="currentPassword"
                    label="Kata sandi saat ini"
                    name="current_password"
                    autocomplete="current-password"
                    :error="errors.current_password"
                />

                <AuthPasswordField
                    id="password"
                    v-model="password"
                    label="Kata sandi baru"
                    name="password"
                    autocomplete="new-password"
                    show-minimum
                    :passwordrules="props.passwordRules"
                    :error="errors.password"
                />

                <AuthPasswordField
                    id="password_confirmation"
                    v-model="passwordConfirmation"
                    label="Ulangi kata sandi baru"
                    name="password_confirmation"
                    autocomplete="new-password"
                    :passwordrules="props.passwordRules"
                    :error="errors.password_confirmation"
                />

                <AuthSubmitButton
                    class="mt-2 sm:w-auto sm:self-start sm:px-8"
                    label="Simpan kata sandi"
                    :enabled="canSubmitPassword"
                    :processing="processing"
                    data-test="update-password-button"
                />
            </Form>
        </section>

        <section
            v-if="canManageTwoFactor"
            aria-labelledby="two-factor-heading"
            class="mt-6 flex flex-col gap-4 border-t border-border pt-6 lg:mt-8 lg:pt-8"
        >
            <div class="flex flex-col gap-1">
                <div class="flex items-center gap-2">
                    <h2
                        id="two-factor-heading"
                        class="text-base font-semibold text-foreground"
                    >
                        Verifikasi dua langkah
                    </h2>
                    <Badge
                        :variant="twoFactorEnabled ? 'success' : 'secondary'"
                    >
                        {{ twoFactorEnabled ? 'Aktif' : 'Belum aktif' }}
                    </Badge>
                </div>
                <p class="text-sm text-muted-foreground">
                    {{
                        twoFactorEnabled
                            ? 'Saat masuk, kamu diminta kode dari aplikasi autentikator di HP.'
                            : 'Setelah diaktifkan, kamu diminta kode dari aplikasi autentikator di HP setiap kali masuk.'
                    }}
                </p>
            </div>

            <template v-if="!twoFactorEnabled">
                <Button
                    v-if="hasSetupData"
                    type="button"
                    size="xl"
                    class="w-full sm:w-auto sm:self-start sm:px-8"
                    @click="showSetupModal = true"
                >
                    Lanjutkan pengaturan
                </Button>
                <Form
                    v-else
                    v-bind="enable.form()"
                    @success="showSetupModal = true"
                    #default="{ processing }"
                >
                    <AuthSubmitButton
                        class="sm:w-auto sm:px-8"
                        label="Aktifkan"
                        aria-label="Aktifkan verifikasi dua langkah"
                        :enabled="!processing"
                        :processing="processing"
                    />
                </Form>
            </template>

            <template v-else>
                <Form v-bind="disable.form()" #default="{ processing }">
                    <Button
                        type="submit"
                        variant="outline"
                        size="xl"
                        class="w-full border-om-sale-text/30 text-om-sale-text hover:bg-om-sale-soft hover:text-om-sale-text sm:w-auto"
                        aria-label="Nonaktifkan verifikasi dua langkah"
                        :disabled="processing"
                    >
                        Nonaktifkan
                    </Button>
                </Form>

                <TwoFactorRecoveryCodes />
            </template>

            <TwoFactorSetupModal
                v-model:isOpen="showSetupModal"
                :requiresConfirmation="requiresConfirmation"
                :twoFactorEnabled="twoFactorEnabled"
            />
        </section>
    </div>
</template>
