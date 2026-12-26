<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { nextTick, onMounted, ref, useTemplateRef } from 'vue';
import AlertError from '@/components/alert-error.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useTwoFactorAuth } from '@/composables/useTwoFactorAuth';
import { regenerateRecoveryCodes } from '@/routes/two-factor';

const { recoveryCodesList, fetchRecoveryCodes, errors } = useTwoFactorAuth();
const isRecoveryCodesVisible = ref<boolean>(false);
const recoveryCodeSectionRef = useTemplateRef('recoveryCodeSectionRef');

const toggleRecoveryCodesVisibility = async () => {
    if (!isRecoveryCodesVisible.value && !recoveryCodesList.value.length) {
        await fetchRecoveryCodes();
    }

    isRecoveryCodesVisible.value = !isRecoveryCodesVisible.value;

    if (isRecoveryCodesVisible.value) {
        await nextTick();
        recoveryCodeSectionRef.value?.scrollIntoView({ behavior: 'smooth' });
    }
};

onMounted(async () => {
    if (!recoveryCodesList.value.length) {
        await fetchRecoveryCodes();
    }
});
</script>

<template>
    <Card class="w-full">
        <CardHeader>
            <CardTitle>Kode pemulihan</CardTitle>
            <CardDescription>
                Simpan di tempat aman. Dipakai kalau HP autentikator hilang. Kode yang
                sudah dipakai diganti kode baru, jadi simpan ulang daftarnya setelah itu.
            </CardDescription>
        </CardHeader>

        <CardContent class="flex flex-col gap-3">
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    @click="toggleRecoveryCodesVisibility"
                >
                    {{
                        isRecoveryCodesVisible
                            ? 'Sembunyikan kode'
                            : 'Lihat kode pemulihan'
                    }}
                </Button>

                <Form
                    v-if="isRecoveryCodesVisible && recoveryCodesList.length"
                    v-bind="regenerateRecoveryCodes.form()"
                    method="post"
                    :options="{ preserveScroll: true }"
                    @success="fetchRecoveryCodes"
                    #default="{ processing }"
                >
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="processing"
                    >
                        Buat ulang kode
                    </Button>
                </Form>
            </div>

            <div v-if="isRecoveryCodesVisible">
                <AlertError v-if="errors?.length" :errors="errors" />
                <div v-else class="flex flex-col gap-2">
                    <div
                        ref="recoveryCodeSectionRef"
                        class="grid gap-1 rounded-md bg-muted p-3 font-mono text-sm text-foreground sm:grid-cols-2"
                    >
                        <template v-if="!recoveryCodesList.length">
                            <Skeleton
                                v-for="n in 8"
                                :key="n"
                                class="h-5 w-full"
                            />
                        </template>
                        <div
                            v-else
                            v-for="(code, index) in recoveryCodesList"
                            :key="index"
                        >
                            {{ code }}
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground select-none">
                        Tiap kode hanya bisa dipakai sekali. Butuh yang baru?
                        Pilih
                        <span class="font-medium text-foreground"
                            >Buat ulang kode</span
                        >.
                    </p>
                </div>
            </div>
        </CardContent>
    </Card>
</template>
