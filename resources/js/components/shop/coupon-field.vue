<script setup lang="ts">
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Ticket } from 'lucide-vue-next';
import { computed } from 'vue';
import InputError from '@/components/input-error.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import * as cartCoupon from '@/routes/shop/cart/coupon';

const props = defineProps<{
    // The cart the page shows: a coupon applied or removed from a page
    // loaded before another tab or the app replaced the cart is refused.
    cartId: number | null;
    couponCode?: string | null;
    discountTotal?: number;
}>();

const page = usePage();

const form = useForm({
    code: '',
});

const appliedCode = computed(() => props.couponCode ?? null);
const couponHasNoDiscount = computed(
    () =>
        Boolean(appliedCode.value) &&
        props.discountTotal !== undefined &&
        props.discountTotal <= 0,
);
const codeError = computed(
    () =>
        form.errors.code ||
        (page.props.errors as Record<string, string> | undefined)?.code,
);

function applyCoupon(): void {
    form.transform((data) => ({
        code: data.code.trim().toUpperCase(),
        cart_id: props.cartId,
    })).post(cartCoupon.store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function removeCoupon(): void {
    router.delete(cartCoupon.destroy.url(), {
        data: { cart_id: props.cartId },
        preserveScroll: true,
    });
}
</script>

<template>
    <div class="flex flex-col gap-2">
        <Label for="coupon-code">Kode kupon</Label>

        <Alert
            v-if="appliedCode"
            :variant="couponHasNoDiscount ? 'warning' : 'success'"
            class="flex items-center justify-between gap-3 px-3 py-2"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                <Ticket
                    :class="[
                        'size-4 shrink-0',
                        couponHasNoDiscount
                            ? 'text-om-warning'
                            : 'text-om-success',
                    ]"
                />
                <div class="min-w-0">
                    <AlertTitle class="text-sm font-medium">{{
                        appliedCode
                    }}</AlertTitle>
                    <AlertDescription class="text-xs">
                        {{
                            couponHasNoDiscount
                                ? 'Kupon belum memenuhi syarat. Hapus atau ubah isi keranjang.'
                                : 'Kupon diterapkan'
                        }}
                    </AlertDescription>
                </div>
            </div>
            <Button
                type="button"
                variant="ghost"
                class="shrink-0 px-3 text-destructive hover:bg-om-sale-soft hover:text-destructive"
                @click="removeCoupon"
            >
                Hapus
            </Button>
        </Alert>

        <template v-else>
            <form
                class="flex flex-wrap items-center gap-2"
                @submit.prevent="applyCoupon"
            >
                <Input
                    id="coupon-code"
                    v-model="form.code"
                    type="text"
                    name="code"
                    autocomplete="off"
                    class="h-11 min-w-0 grow basis-28"
                    :aria-invalid="Boolean(codeError) || undefined"
                />
                <Button
                    type="submit"
                    variant="outline"
                    size="xl"
                    class="shrink-0 px-4"
                    :disabled="form.processing || !form.code.trim()"
                >
                    Terapkan
                </Button>
            </form>
            <InputError :message="codeError" />
        </template>
    </div>
</template>
