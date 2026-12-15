import { EmptyState } from '@/components/empty-state';
import { ErrorBanner } from '@/components/error-banner';
import { Field, FieldFrame, inputA11yProps } from '@/components/field';
import { LoginPrompt } from '@/components/login-prompt';
import { ProductImage } from '@/components/product-image';
import { Screen } from '@/components/screen';
import {
  LogoImage,
  OptionCard,
  Section,
  StatusPill,
  StickyBar,
  SummaryRow,
} from '@/components/shop';
import { SectionSkeleton } from '@/components/skeletons';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { PLACEHOLDER_COLOR } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { Text } from '@/components/ui/text';
import { KeyboardAvoider } from '@/components/keyboard-avoider';
import {
  LEGACY_CAPABILITIES,
  PROVIDER_TIMEOUT_MS,
  api,
  apiFieldErrors,
  destinationRegion,
  errorMessage,
  findPlacedOrder,
  resendVerificationEmail,
  serverNow,
  type Cart,
  type CheckoutPayload,
  type Destination,
  type PaymentMethodOption,
  type SavedAddress,
  type ShippingRate,
} from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { useCart } from '@/lib/cart';
import {
  PIN_POINT_REGEX,
  allSelectedRatesSupportCod,
  cartNotice,
  courierSelection,
  deliveryReview,
  destinationResultScrollTarget,
  etaLabel,
  orderRefused,
  paymentDisabledReason,
  paymentSelectionAfter,
  placeOrderBody,
  rateCodStatus,
  resolveDestinationSearchError,
  resolveEmptyShippingHint,
  shippingOptionBody,
  withShownCart,
} from '@/lib/checkout-helpers';
import { formatMoney, mediaUrl } from '@/lib/format';
import { isNetworkFailure, TimeoutError } from '@/lib/network';
import { ripple } from '@/lib/ripple';
import { COLORS } from '@/lib/theme';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import { Stack, useNavigation, useRouter } from 'expo-router';
import {
  Check,
  CircleAlert,
  CreditCard,
  Landmark,
  MapPin,
  Plus,
  QrCode,
  Receipt,
  Search,
  ShieldCheck,
  ShoppingCart,
  Store,
  Truck,
} from 'lucide-react-native';
import { useCallback, useEffect, useId, useRef, useState, type RefObject } from 'react';
import {
  Keyboard,
  Platform,
  Pressable,
  ScrollView,
  TextInput,
  View,
  type HostInstance,
  type LayoutChangeEvent,
} from 'react-native';

/** What the checkout is waiting for. One value instead of a shared boolean, so each control shows its own progress. */
type Busy = 'address' | 'saved' | 'rate' | 'coupon' | 'order' | null;

type AddressField =
  | 'first_name'
  | 'last_name'
  | 'phone_number'
  | 'street_address'
  | 'pin_point'
  | 'destination'
  | 'city'
  | 'state'
  | 'postal_code';

/** Neutral destination keys first, then the rajaongkir_* aliases older API versions send. */
function destinationOf(
  address:
    | {
        destination_id?: string | null;
        destination_label?: string | null;
        rajaongkir_destination_id?: string | null;
        rajaongkir_destination_label?: string | null;
      }
    | null
    | undefined
): { id: string | null; label: string | null } {
  // A "text:" alias is the server's placeholder for builds that predate shipping_capabilities.
  const legacyId = address?.rajaongkir_destination_id;
  return {
    id: address?.destination_id || (legacyId && !legacyId.startsWith('text:') ? legacyId : null),
    label: address?.destination_label || address?.rajaongkir_destination_label || null,
  };
}

/** The sticky bar here is taller than the product page's (it carries a trust line), so lift toasts clear of it. */
const TOAST_OFFSET = 104;

export default function CheckoutScreen() {
  const { user, refresh: refreshAuth } = useAuth();
  const { applyCart } = useCart();
  const router = useRouter();
  const navigation = useNavigation();
  /** True while "Buat pesanan" waits for the server; leaving then would lose the result. */
  const placingRef = useRef(false);
  const scrollRef = useRef<ScrollView>(null);
  const lastNameRef = useRef<TextInput>(null);
  const phoneRef = useRef<TextInput>(null);
  const streetRef = useRef<TextInput>(null);
  const pinPointRef = useRef<TextInput>(null);
  const firstNameRef = useRef<TextInput>(null);
  const destinationRef = useRef<TextInput>(null);
  const cityRef = useRef<TextInput>(null);
  const provinceRef = useRef<TextInput>(null);
  const postalRef = useRef<TextInput>(null);
  const courierY = useRef(0);
  const courierScrollPending = useRef(false);
  const destinationLabelId = useId();
  const [checkout, setCheckout] = useState<CheckoutPayload | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [busy, setBusy] = useState<Busy>(null);
  /** The courier card being applied, so only that card shows a spinner. */
  const [busyRate, setBusyRate] = useState<string | null>(null);
  /** The saved address being applied, for the same reason. */
  const [busyAddress, setBusyAddress] = useState<number | null>(null);
  const [verifyBusy, setVerifyBusy] = useState<'resend' | 'check' | null>(null);
  /** Errors that belong to the address section: shown above "Simpan & hitung ongkir". */
  const [addressError, setAddressError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<AddressField, string>>>({});
  /** Errors for the sticky bar: courier and place-order failures. */
  const [orderError, setOrderError] = useState<string | null>(null);
  const [firstName, setFirstName] = useState('');
  const [lastName, setLastName] = useState('');
  const [street, setStreet] = useState('');
  const [streetPlus, setStreetPlus] = useState('');
  const [pinPoint, setPinPoint] = useState('');
  const [phone, setPhone] = useState('');
  const [city, setCity] = useState('');
  const [province, setProvince] = useState('');
  const [postal, setPostal] = useState('');
  const [destinationQuery, setDestinationQuery] = useState('');
  const [destinations, setDestinations] = useState<Destination[]>([]);
  const [destination, setDestination] = useState<Destination | null>(null);
  const [destIssue, setDestIssue] = useState<{ error: boolean; text: string } | null>(null);
  const [destFocused, setDestFocused] = useState(false);
  const [destTouched, setDestTouched] = useState(false);
  const [searching, setSearching] = useState(false);
  const [selectedRate, setSelectedRate] = useState<string | null>(null);
  const [selectedRatesByShipment, setSelectedRatesByShipment] = useState<Record<string, string>>(
    {}
  );
  const [selectedPayment, setSelectedPayment] = useState<number | null>(null);
  /** The checkout revision the screen shows: the courier and method shown are picked for it. */
  const shownRevision = useRef<string | null>(null);
  /** The method the last checkout answer held for that revision (a local tap may differ). */
  const shownServerMethod = useRef<number | null>(null);
  const [editingAddress, setEditingAddress] = useState(false);
  const [newAddressOpen, setNewAddressOpen] = useState(false);
  /**
   * With a required destination the region comes from the picked row; when the row lacks
   * a field (the provider does not know the postal code, say) the region fields open up.
   */
  const [regionEditable, setRegionEditable] = useState(false);

  const applyCheckout = useCallback(
    (data: CheckoutPayload) => {
      setCheckout(data);
      applyCart(data.cart);
      const address = data.shipping_address;
      if (!address && user) {
        setFirstName((value) => value || user.first_name || '');
        setLastName((value) => value || user.last_name || '');
        setPhone((value) => value || user.phone_number || '');
      }
      if (address) {
        setFirstName(address.first_name ?? '');
        setLastName(address.last_name ?? '');
        setStreet(address.street_address ?? '');
        setStreetPlus(address.street_address_plus ?? '');
        setPinPoint(address.pin_point ?? '');
        setPhone(address.phone_number ?? '');
        setCity(address.city ?? '');
        setProvince(address.state ?? '');
        setPostal(address.postal_code ?? '');
        const current = destinationOf(address);
        if (current.id) {
          setDestination({
            id: current.id,
            label: current.label ?? address.city ?? current.id,
          });
        } else {
          setDestination(null);
        }
      }
      // The courier and the method come from this answer and its revision only.
      const courier = courierSelection(data);
      setSelectedRate(courier.rate);
      setSelectedRatesByShipment(courier.byShipment);
      const previous = {
        revision: shownRevision.current,
        serverMethodId: shownServerMethod.current,
      };
      shownRevision.current = data.checkout_revision ?? null;
      shownServerMethod.current = data.payment?.id ?? null;
      setSelectedPayment((methodId) => paymentSelectionAfter({ methodId, ...previous }, data));
    },
    [applyCart, user]
  );

  const load = useCallback(async () => {
    if (!user) {
      setLoading(false);
      return;
    }
    setLoadError(null);
    setAddressError(null);
    try {
      const res = await api<{ data: CheckoutPayload }>('/checkout');
      const saved = res.data.saved_addresses ?? [];
      if (!res.data.shipping_address && saved.length > 0 && res.data.cart.lines.length > 0) {
        // Like marketplace apps: start from the primary saved address.
        const primary = saved.find((row) => row.shipping_default) ?? saved[0];
        try {
          const applied = await api<{ data: CheckoutPayload }>('/checkout/shipping-address/saved', {
            method: 'POST',
            body: JSON.stringify(withShownCart({ address_id: primary.id }, res.data.cart)),
            timeoutMs: PROVIDER_TIMEOUT_MS,
          });
          applyCheckout(applied.data);
          // The first read told what changed in the cart; this payload came after it.
          const notice = cartNotice(res.data.cart);
          if (notice) {
            toast.show({ message: notice, bottomOffset: TOAST_OFFSET });
          }
          return;
        } catch (e) {
          // Surface why the default saved address could not be used; fall back to manual selection.
          setAddressError(
            errorMessage(
              e,
              'Alamat utama belum bisa dipakai. Pilih alamat atau lengkapi kecamatannya.'
            )
          );
        }
      }
      applyCheckout(res.data);
    } catch (e) {
      setLoadError(errorMessage(e, 'Gagal memuat checkout'));
    } finally {
      setLoading(false);
    }
  }, [applyCheckout, user]);

  useEffect(() => {
    void load();
  }, [load]);

  // Back (header, Android button) is held while the order is being created: the order may still
  // be placed, and the success screen would then replace whatever page the user moved to.
  useEffect(
    () =>
      navigation.addListener('beforeRemove', (event) => {
        if (!placingRef.current) {
          return;
        }
        event.preventDefault();
        toast.show({ message: 'Pesanan sedang dibuat. Tunggu sebentar, ya.' });
      }),
    [navigation]
  );

  const capabilities = checkout?.shipping_capabilities ?? LEGACY_CAPABILITIES;
  const searchEnabled = capabilities.destination_search;
  /** City, province and postal code come from the picked destination instead of free text. */
  const regionFromDestination = capabilities.requires_destination;

  const shippingAmount = checkout?.shipping_option?.amount ?? 0;
  const goodsTotal = checkout?.cart.totals.total ?? 0;
  const payable = goodsTotal + shippingAmount;
  const currency = checkout?.cart.currency || 'IDR';
  const allocation = checkout?.allocation ?? [];
  const isSplitShipment = allocation.length > 1;
  const ratesSupportCod = checkout
    ? allSelectedRatesSupportCod({
        isSplitShipment,
        allocation,
        shippingRates: checkout.shipping_rates ?? [],
        selectedRate,
        shippingRatesByShipment: checkout.shipping_rates_by_shipment,
        selectedRatesByShipment,
      })
    : true;
  const checkoutPaymentMethods = checkout?.payment_methods;
  const chosenMethod = checkoutPaymentMethods?.find((method) => method.id === selectedPayment);
  const chosenDisabledReason = chosenMethod
    ? paymentDisabledReason(chosenMethod, { amount: payable, currency, ratesSupportCod })
    : null;

  useEffect(() => {
    if (selectedPayment === null || !checkoutPaymentMethods) {
      return;
    }
    const method = checkoutPaymentMethods.find((m) => m.id === selectedPayment);
    if (
      !method ||
      paymentDisabledReason(method, { amount: payable, currency, ratesSupportCod }) !== null
    ) {
      setSelectedPayment(null);
    }
  }, [selectedPayment, checkoutPaymentMethods, ratesSupportCod, payable, currency]);

  useEffect(() => {
    const query = destinationQuery.trim();
    if (!searchEnabled || query.length < 2) {
      setDestinations([]);
      setDestIssue(null);
      setSearching(false);
      return;
    }
    let stale = false;
    const handle = setTimeout(() => {
      setSearching(true);
      setDestIssue(null);
      void api<{ data: Destination[] }>(`/checkout/destinations?q=${encodeURIComponent(query)}`)
        .then((res) => {
          if (stale) {
            return;
          }
          const rows = res.data ?? [];
          setDestinations(rows);
          setDestIssue(
            rows.length === 0
              ? { error: false, text: 'Kecamatan tidak ditemukan. Coba nama lain atau kode pos.' }
              : null
          );
        })
        .catch((e) => {
          if (stale) {
            return;
          }
          setDestinations([]);
          setDestIssue({
            error: true,
            text: resolveDestinationSearchError(e, errorMessage),
          });
        })
        .finally(() => {
          if (!stale) {
            setSearching(false);
          }
        });
    }, 350);
    return () => {
      // Ignore a response for an older query that lands after a newer one.
      stale = true;
      clearTimeout(handle);
    };
  }, [destinationQuery, searchEnabled]);

  // The kecamatan results open below the field. With the keyboard up they would sit under the
  // keyboard and the sticky total bar, so bring the field to the top of the visible area.
  useEffect(() => {
    const input = destinationRef.current;
    const scroll = scrollRef.current as unknown as {
      getInnerViewRef?: () => HostInstance | null;
    } | null;
    const inner = scroll?.getInnerViewRef?.();
    if (destinations.length === 0 || !destFocused || !input || !inner) {
      return;
    }
    input.measureLayout(
      inner,
      (_x, y) =>
        scrollRef.current?.scrollTo({ y: destinationResultScrollTarget(y), animated: true }),
      () => {
        // Not measurable (unmounted): leave the scroll position alone.
      }
    );
  }, [destinations, destFocused]);

  function clearFieldError(field: AddressField) {
    setFieldErrors((current) => {
      if (!current[field]) {
        return current;
      }
      const next = { ...current };
      delete next[field];
      return next;
    });
  }

  /** Scrolls the courier section to the top once the address form has collapsed above it. */
  function scrollToCourier() {
    courierScrollPending.current = true;
    // onLayout does it as soon as the section moves; this is the fallback when it does not.
    setTimeout(flushCourierScroll, 350);
  }

  function flushCourierScroll() {
    if (!courierScrollPending.current) {
      return;
    }
    courierScrollPending.current = false;
    scrollRef.current?.scrollTo({ y: Math.max(0, courierY.current), animated: true });
  }

  function onCourierLayout(event: LayoutChangeEvent) {
    courierY.current = event.nativeEvent.layout.y;
    flushCourierScroll();
  }

  /** Client-side checks that name the field, so nothing is silently disabled. */
  function validateAddress(): Partial<Record<AddressField, string>> {
    const errors: Partial<Record<AddressField, string>> = {};
    const digits = phone.replace(/\D/g, '').length;
    if (!firstName.trim()) {
      errors.first_name = 'Isi nama depan';
    }
    if (!lastName.trim()) {
      errors.last_name = 'Isi nama belakang';
    }
    if (!phone.trim()) {
      errors.phone_number = 'Isi nomor HP';
    } else if (digits < 8 || digits > 15) {
      errors.phone_number = 'Nomor HP tidak valid';
    }
    if (!street.trim()) {
      errors.street_address = 'Isi alamat lengkap';
    }
    if (
      capabilities.requires_coordinates &&
      pinPoint.trim() !== '' &&
      !PIN_POINT_REGEX.test(pinPoint.trim())
    ) {
      errors.pin_point = 'Format koordinat harus lintang,bujur (contoh: -6.200000,106.816666)';
    }
    if (regionFromDestination) {
      if (!destination) {
        errors.destination = 'Pilih kecamatan dari daftar';
        return errors;
      }
      // The picked destination fills the region; a field it lacks is typed by the customer.
      if (!city.trim()) {
        errors.city = 'Isi kota atau kabupaten';
      }
      if (!postal.trim()) {
        errors.postal_code = 'Isi kode pos';
      }
      return errors;
    }
    if (!city.trim()) {
      errors.city = 'Isi kota atau kabupaten';
    }
    if (!province.trim()) {
      errors.state = 'Isi provinsi';
    }
    if (!/^\d{5}$/.test(postal.trim())) {
      errors.postal_code = postal.trim() ? 'Kode pos 5 angka' : 'Isi kode pos';
    }
    return errors;
  }

  function focusFirstInvalid(errors: Partial<Record<AddressField, string>>) {
    const order: [AddressField, RefObject<TextInput | null>][] = [
      ['first_name', firstNameRef],
      ['last_name', lastNameRef],
      ['phone_number', phoneRef],
      ['street_address', streetRef],
      ['pin_point', pinPointRef],
      ['destination', destinationRef],
      ['city', cityRef],
      ['state', provinceRef],
      ['postal_code', postalRef],
    ];
    const first = order.find(([field]) => errors[field]);
    first?.[1].current?.focus();
  }

  async function saveAddress() {
    if (busy !== null) {
      return;
    }
    const errors = validateAddress();
    if (Object.keys(errors).length > 0) {
      if (errors.city || errors.postal_code || errors.state) {
        setRegionEditable(true);
      }
      setFieldErrors(errors);
      setDestTouched(true);
      setAddressError(null);
      focusFirstInvalid(errors);
      return;
    }
    // The region fields hold what the picked destination provided (or what was typed).
    const picked = destination;
    const region = { postal_code: postal.trim(), city: city.trim(), state: province.trim() };
    Keyboard.dismiss();
    setBusy('address');
    setAddressError(null);
    setFieldErrors({});
    try {
      const res = await api<{ data: CheckoutPayload }>('/checkout/shipping-address', {
        method: 'POST',
        timeoutMs: PROVIDER_TIMEOUT_MS,
        // Only for the cart this screen shows (withShownCart()).
        body: JSON.stringify(
          withShownCart(
            {
              first_name: firstName.trim(),
              last_name: lastName.trim(),
              street_address: street.trim(),
              ...(streetPlus.trim() ? { street_address_plus: streetPlus.trim() } : {}),
              ...region,
              phone_number: phone.trim(),
              ...(picked ? { destination_id: picked.id, destination_label: picked.label } : {}),
              ...(pinPoint.trim() ? { pin_point: pinPoint.trim() } : {}),
            },
            checkout?.cart
          )
        ),
      });
      applyCheckout(res.data);
      setEditingAddress(false);
      scrollToCourier();
      toast.show({
        tone: 'success',
        message: 'Alamat disimpan, pilih kurir',
        bottomOffset: TOAST_OFFSET,
      });
    } catch (e) {
      const server = apiFieldErrors(e);
      const mapped: Partial<Record<AddressField, string>> = {};
      const leftover: string[] = [];
      for (const [key, messages] of Object.entries(server)) {
        const message = messages[0];
        switch (key) {
          case 'first_name':
          case 'last_name':
          case 'phone_number':
          case 'street_address':
            mapped[key] = message;
            break;
          case 'postal_code':
          case 'city':
          case 'state':
            if (regionFromDestination && !regionEditable) {
              mapped.destination = message;
            } else {
              mapped[key] = message;
            }
            break;
          case 'destination_id':
          case 'rajaongkir_destination_id':
            mapped.destination = message;
            break;
          case 'pin_point':
          case 'rajaongkir_pin_point':
            mapped.pin_point = message;
            break;
          default:
            leftover.push(message);
        }
      }
      if (Object.keys(mapped).length > 0) {
        setFieldErrors(mapped);
        setDestTouched(true);
        focusFirstInvalid(mapped);
      }
      if (leftover.length > 0) {
        setAddressError(leftover[0]);
      } else if (Object.keys(mapped).length === 0) {
        setAddressError(errorMessage(e, 'Gagal menyimpan alamat'));
      }
    } finally {
      setBusy(null);
    }
  }

  async function useSavedAddress(address: SavedAddress) {
    if (busy !== null) {
      return;
    }
    setBusy('saved');
    setBusyAddress(address.id);
    setAddressError(null);
    try {
      const res = await api<{ data: CheckoutPayload }>('/checkout/shipping-address/saved', {
        method: 'POST',
        body: JSON.stringify(withShownCart({ address_id: address.id }, checkout?.cart)),
        timeoutMs: PROVIDER_TIMEOUT_MS,
      });
      applyCheckout(res.data);
      setEditingAddress(false);
    } catch (e) {
      setAddressError(errorMessage(e, 'Alamat belum bisa dipakai'));
    } finally {
      setBusy(null);
      setBusyAddress(null);
    }
  }

  async function chooseRate(rate: ShippingRate) {
    if (busy !== null) {
      return;
    }
    const code = String(rate.service_code);
    setBusy('rate');
    setBusyRate(code);
    setOrderError(null);
    try {
      const res = await api<{ data: CheckoutPayload }>('/checkout/shipping-option', {
        method: 'POST',
        body: JSON.stringify(
          shippingOptionBody({ service_code: rate.service_code }, checkout?.checkout_revision)
        ),
        timeoutMs: PROVIDER_TIMEOUT_MS,
      });
      applyCheckout(res.data);
    } catch (e) {
      setOrderError(errorMessage(e, 'Gagal memilih kurir'));
      if (orderRefused(e)) {
        // Refused for a checkout the website or another device changed: show the current one.
        await load();
      }
    } finally {
      setBusy(null);
      setBusyRate(null);
    }
  }

  async function chooseRateForShipment(inventoryId: number, rate: ShippingRate) {
    if (busy !== null || !checkout?.allocation) {
      return;
    }
    const code = String(rate.service_code);
    const previousRatesByShipment = selectedRatesByShipment;
    const nextRates: Record<string, string> = {
      ...selectedRatesByShipment,
      [String(inventoryId)]: code,
    };
    setSelectedRatesByShipment(nextRates);
    const allPicked = checkout.allocation.every((s) => Boolean(nextRates[String(s.inventory_id)]));
    if (!allPicked) {
      return;
    }
    setBusy('rate');
    setBusyRate(`${inventoryId}:${code}`);
    setOrderError(null);
    try {
      const res = await api<{ data: CheckoutPayload }>('/checkout/shipping-option', {
        method: 'POST',
        body: JSON.stringify(shippingOptionBody({ rates: nextRates }, checkout.checkout_revision)),
        timeoutMs: PROVIDER_TIMEOUT_MS,
      });
      applyCheckout(res.data);
    } catch (e) {
      setSelectedRatesByShipment(previousRatesByShipment);
      setOrderError(errorMessage(e, 'Gagal memilih kurir'));
      if (orderRefused(e)) {
        await load();
      }
    } finally {
      setBusy(null);
      setBusyRate(null);
    }
  }

  async function removeCoupon() {
    if (busy !== null) {
      return;
    }
    setBusy('coupon');
    setOrderError(null);
    try {
      // Only on the cart this screen shows (withShownCart()).
      await api<{ data: Cart }>('/cart/coupon', {
        method: 'DELETE',
        body: JSON.stringify(withShownCart({}, checkout?.cart)),
      });
      await load();
      toast.show({ message: 'Kupon dihapus', tone: 'success', bottomOffset: TOAST_OFFSET });
    } catch (e) {
      setOrderError(errorMessage(e, 'Gagal menghapus kupon'));
    } finally {
      setBusy(null);
    }
  }

  async function placeOrder() {
    if (busy !== null) {
      return;
    }
    if (!selectedPayment) {
      setOrderError('Pilih metode pembayaran.');
      return;
    }
    if (chosenDisabledReason) {
      setOrderError(chosenDisabledReason);
      return;
    }
    setBusy('order');
    placingRef.current = true;
    setOrderError(null);
    const submittedAtMs = serverNow();
    try {
      const res = await api<{ data: { number: string; payment_error?: string | null } }>(
        '/checkout/place-order',
        {
          method: 'POST',
          // The server refuses the order when it would charge another total, or ship to a
          // checkout the website or another device changed since this screen loaded it.
          body: JSON.stringify(
            placeOrderBody(selectedPayment, payable, checkout?.checkout_revision)
          ),
          timeoutMs: PROVIDER_TIMEOUT_MS,
        }
      );
      applyCart(null);
      placingRef.current = false;
      // The success screen replaces this page, so Back never returns to an emptied checkout.
      router.replace({
        pathname: '/order-placed',
        params: {
          number: res.data.number,
          ...(res.data.payment_error ? { notice: res.data.payment_error } : {}),
        },
      });
    } catch (e) {
      if (e instanceof TimeoutError || isNetworkFailure(e)) {
        // The order may exist even though the answer never arrived: look before offering a retry.
        const found = await findPlacedOrder(submittedAtMs);
        if (found.state === 'placed') {
          applyCart(null);
          placingRef.current = false;
          router.replace({ pathname: '/order-placed', params: { number: found.number } });
          return;
        }
        if (found.state === 'unknown') {
          setOrderError(
            'Kami belum bisa memastikan pesananmu sudah dibuat atau belum. Cek Pesanan saya dulu sebelum mencoba lagi, supaya tidak ada pesanan ganda.'
          );
          return;
        }
      }
      if (orderRefused(e)) {
        await load();
      }
      setOrderError(errorMessage(e, 'Gagal membuat pesanan'));
    } finally {
      placingRef.current = false;
      setBusy(null);
    }
  }

  if (!user) {
    return (
      <Screen title="Checkout">
        <LoginPrompt
          icon={ShoppingCart}
          title="Masuk untuk lanjut checkout"
          body="Keranjangmu tetap tersimpan. Masuk atau daftar sebentar, lalu lanjut ke alamat dan pembayaran."
          redirect="/checkout"
        />
      </Screen>
    );
  }

  if (loading) {
    return (
      <Screen
        title="Checkout"
        surface
        loading={
          <>
            <SectionSkeleton />
            <SectionSkeleton />
            <SectionSkeleton />
            <SectionSkeleton />
          </>
        }
      />
    );
  }

  if (loadError && !checkout) {
    return (
      <Screen title="Checkout">
        <EmptyState
          tone="error"
          title="Checkout belum bisa dimuat"
          message={loadError}
          actionLabel="Coba lagi"
          onAction={() => {
            setLoading(true);
            void load();
          }}
        />
      </Screen>
    );
  }

  if (!checkout?.cart.lines.length) {
    return (
      <Screen title="Checkout">
        <EmptyState
          illustration="cart-empty"
          title="Keranjang masih kosong"
          message="Pilih produk dulu, lalu kembali ke sini."
          actionLabel="Belanja sekarang"
          // dismissTo, not replace: replace would mount a second (tabs) navigator on top.
          onAction={() => router.dismissTo('/(tabs)')}
        />
      </Screen>
    );
  }

  const discount = checkout.cart.totals.discount ?? 0;
  const tax = checkout.cart.totals.tax ?? 0;
  const taxInclusive = checkout.cart.totals.tax_inclusive ?? true;
  const allSplitRatesSelected =
    !isSplitShipment ||
    allocation.every((s) => Boolean(selectedRatesByShipment[String(s.inventory_id)]));
  const itemCount = checkout.cart.lines.reduce((sum, line) => sum + line.quantity, 0);
  const canPlace = Boolean(
    selectedRate &&
    allSplitRatesSelected &&
    chosenMethod &&
    chosenDisabledReason === null &&
    busy === null
  );
  const address = checkout.shipping_address;
  const review = checkout.shipping_option ? deliveryReview(checkout) : null;
  const showAddressEditor = editingAddress || !address;
  const saved = checkout.saved_addresses ?? [];
  const showForm = showAddressEditor && (saved.length === 0 || newAddressOpen);
  const ratesLoading = busy === 'address' || busy === 'saved';
  const priceLoading = busy === 'rate';

  const destinationMessage =
    fieldErrors.destination ??
    (destIssue?.error ? destIssue.text : null) ??
    (regionFromDestination && destTouched && !destFocused && !destination
      ? 'Pilih kecamatan dari daftar'
      : null);
  const destinationState = destFocused
    ? 'focused'
    : destinationMessage
      ? 'error'
      : destination
        ? 'chosen'
        : 'idle';

  const addressBanner = addressError ? (
    <ErrorBanner message={addressError} className="mx-0 mb-3 mt-0" />
  ) : null;

  const emailVerified = Boolean(user?.email_verified_at);

  async function handleResendVerification() {
    if (verifyBusy) {
      return;
    }
    setVerifyBusy('resend');
    try {
      const res = await resendVerificationEmail();
      toast.show({
        tone: 'success',
        message: res.message || 'Email verifikasi berhasil dikirim ulang.',
        bottomOffset: TOAST_OFFSET,
      });
    } catch (e) {
      toast.show({
        tone: 'error',
        message: errorMessage(e, 'Gagal mengirim ulang email verifikasi.'),
        bottomOffset: TOAST_OFFSET,
      });
    } finally {
      setVerifyBusy(null);
    }
  }

  async function handleCheckVerification() {
    if (verifyBusy) {
      return;
    }
    setVerifyBusy('check');
    try {
      await refreshAuth();
      toast.show({
        tone: 'info',
        message: 'Status verifikasi diperbarui.',
        bottomOffset: TOAST_OFFSET,
      });
    } finally {
      setVerifyBusy(null);
    }
  }

  const body = (
    <>
      <ScrollView
        ref={scrollRef}
        contentContainerClassName="pb-4"
        keyboardShouldPersistTaps="handled"
        keyboardDismissMode="on-drag"
        // iOS insets the scroll content itself and the bar stays under the keyboard; Android is
        // handled by the KeyboardAvoider around this body. Using both on iOS would adjust
        // twice and leave a blank gap.
        automaticallyAdjustKeyboardInsets>
        {user && !emailVerified ? (
          <View className="mx-4 mt-3 rounded-md bg-om-warning-soft p-3.5">
            <Text className="text-[14px] font-bold text-om-warning">Email belum terverifikasi</Text>
            <Text className="mt-1 text-[12px] leading-4 text-om-warning">
              Cek kotak masuk ({user.email}) lalu klik tautan verifikasi sebelum membuat pesanan.
            </Text>
            <View className="mt-3 flex-row flex-wrap gap-2">
              <Button
                variant="outline"
                size="sm"
                loading={verifyBusy === 'resend'}
                disabled={verifyBusy !== null}
                onPress={() => void handleResendVerification()}
                className="min-h-10 rounded-md border-om-navy bg-white px-3">
                <Text className="text-[12px] font-bold text-om-navy">Kirim ulang verifikasi</Text>
              </Button>
              <Button
                variant="default"
                size="sm"
                loading={verifyBusy === 'check'}
                disabled={verifyBusy !== null}
                onPress={() => void handleCheckVerification()}
                className="min-h-10 rounded-md px-3">
                <Text className="text-[12px] font-bold text-white">
                  Sudah verifikasi? Cek status
                </Text>
              </Button>
            </View>
          </View>
        ) : null}
        {/* Address */}
        <Section
          title="Alamat pengiriman"
          icon={MapPin}
          action={address && !editingAddress ? 'Ganti' : address ? 'Batal' : undefined}
          onAction={() => {
            setEditingAddress((value) => !value);
            setAddressError(null);
            setFieldErrors({});
          }}>
          {address && !editingAddress ? (
            <View>
              <Text className="text-[14px] font-bold">
                {address.first_name} {address.last_name}
                <Text className="text-[13px] font-normal text-muted-foreground">
                  {address.phone_number ? ` · ${address.phone_number}` : ''}
                </Text>
              </Text>
              <Text className="mt-1 text-[13px] leading-5">{address.street_address}</Text>
              <Text className="text-[12px] leading-5 text-muted-foreground">
                {destinationOf(address).label ?? address.city}
              </Text>
            </View>
          ) : null}

          {showAddressEditor ? (
            <View>
              {saved.length > 0 ? (
                <View className="mb-3">
                  <Text className="mb-2 text-[13px] font-medium text-muted-foreground">
                    Alamat tersimpan
                  </Text>
                  {saved.map((row) => {
                    const active =
                      address?.street_address === row.street_address && address?.city === row.city;
                    return (
                      <OptionCard
                        key={row.id}
                        selected={active}
                        disabled={busy !== null}
                        loading={busy === 'saved' && busyAddress === row.id}
                        onPress={() => void useSavedAddress(row)}
                        title={`${row.first_name} ${row.last_name}`}
                        subtitle={`${row.street_address}, ${destinationOf(row).label ?? row.city}`}
                      />
                    );
                  })}
                </View>
              ) : null}

              {saved.length > 0 && !newAddressOpen ? (
                <Pressable
                  accessibilityRole="button"
                  onPress={() => {
                    setAddressError(null);
                    setNewAddressOpen(true);
                  }}
                  android_ripple={ripple.row}
                  className="min-h-11 flex-row items-center justify-center gap-2 overflow-hidden rounded-md border border-dashed border-om-navy py-3 active:opacity-70">
                  <Icon as={Plus} size={15} className="text-om-navy" />
                  <Text className="text-[13px] font-bold text-om-navy">Tambah alamat baru</Text>
                </Pressable>
              ) : null}
              {!showForm ? addressBanner : null}
              {showForm ? (
                <View className="gap-3">
                  <View className="flex-row gap-2.5">
                    <View className="flex-1">
                      <Field
                        ref={firstNameRef}
                        label="Nama depan"
                        value={firstName}
                        onChangeText={(value) => {
                          setFirstName(value);
                          clearFieldError('first_name');
                        }}
                        error={fieldErrors.first_name}
                        autoComplete="given-name"
                        autoCapitalize="words"
                        returnKeyType="next"
                        submitBehavior="submit"
                        onSubmitEditing={() => lastNameRef.current?.focus()}
                      />
                    </View>
                    <View className="flex-1">
                      <Field
                        ref={lastNameRef}
                        label="Nama belakang"
                        value={lastName}
                        onChangeText={(value) => {
                          setLastName(value);
                          clearFieldError('last_name');
                        }}
                        error={fieldErrors.last_name}
                        autoComplete="family-name"
                        autoCapitalize="words"
                        returnKeyType="next"
                        submitBehavior="submit"
                        onSubmitEditing={() => phoneRef.current?.focus()}
                      />
                    </View>
                  </View>
                  <Field
                    ref={phoneRef}
                    label="Nomor HP"
                    value={phone}
                    onChangeText={(value) => {
                      setPhone(value);
                      clearFieldError('phone_number');
                    }}
                    error={fieldErrors.phone_number}
                    keyboardType="phone-pad"
                    autoComplete="tel"
                    returnKeyType="next"
                    onSubmitEditing={() => streetRef.current?.focus()}
                  />
                  <Field
                    ref={streetRef}
                    multiline
                    label="Alamat lengkap"
                    value={street}
                    onChangeText={(value) => {
                      setStreet(value);
                      clearFieldError('street_address');
                    }}
                    error={fieldErrors.street_address}
                    placeholder="Nama jalan, nomor rumah, RT/RW, patokan"
                    autoComplete="street-address"
                    autoCapitalize="words"
                    returnKeyType="next"
                    submitBehavior="submit"
                    onSubmitEditing={() =>
                      (searchEnabled ? destinationRef : cityRef).current?.focus()
                    }
                  />
                  <Field
                    label="Detail alamat (opsional)"
                    value={streetPlus}
                    onChangeText={setStreetPlus}
                    placeholder="Blok, nomor unit, lantai"
                  />
                  {capabilities.requires_coordinates ? (
                    <Field
                      ref={pinPointRef}
                      label="Koordinat lokasi (opsional)"
                      value={pinPoint}
                      onChangeText={(value) => {
                        setPinPoint(value);
                        clearFieldError('pin_point');
                      }}
                      error={fieldErrors.pin_point}
                      placeholder="-6.200000,106.816666"
                    />
                  ) : null}
                  {searchEnabled ? (
                    <FieldFrame
                      label="Kecamatan atau kode pos"
                      labelId={destinationLabelId}
                      error={destinationMessage}
                      hint={destIssue && !destIssue.error ? destIssue.text : undefined}>
                      <View
                        className={cn(
                          'min-h-11 flex-row items-center rounded-md bg-white',
                          destinationState === 'focused' && 'border-2 border-ring px-[11px]',
                          destinationState === 'error' && 'border-2 border-destructive px-[11px]',
                          destinationState === 'chosen' && 'border-2 border-om-success px-[11px]',
                          destinationState === 'idle' && 'border border-input px-3'
                        )}>
                        <Icon as={Search} size={16} color={COLORS.slate} />
                        <TextInput
                          ref={destinationRef}
                          placeholder="Contoh: Kebayoran Baru atau 12120"
                          placeholderTextColor={PLACEHOLDER_COLOR}
                          selectionColor={COLORS.navy}
                          cursorColor={COLORS.navy}
                          maxFontSizeMultiplier={1.3}
                          value={destination ? destination.label : destinationQuery}
                          onChangeText={(value) => {
                            if (destination) {
                              // Editing a picked kecamatan starts a new search, not one for its
                              // whole label: backspace or a one-character edit empties the field,
                              // typing at the end keeps only the new characters, and replacing
                              // the selected label (select all + type/paste) keeps the new text.
                              const label = destination.label;
                              setDestination(null);
                              setDestinationQuery(
                                value.startsWith(label)
                                  ? value.slice(label.length)
                                  : label.startsWith(value) ||
                                      Math.abs(value.length - label.length) <= 1
                                    ? ''
                                    : value
                              );
                            } else {
                              setDestinationQuery(value);
                            }
                            clearFieldError('destination');
                          }}
                          onFocus={() => setDestFocused(true)}
                          onBlur={() => {
                            setDestFocused(false);
                            setDestTouched(true);
                          }}
                          returnKeyType="search"
                          onSubmitEditing={() => Keyboard.dismiss()}
                          autoComplete="postal-code"
                          autoCorrect={false}
                          {...inputA11yProps(
                            'Kecamatan atau kode pos',
                            destinationLabelId,
                            destinationMessage
                          )}
                          className="ml-2 min-h-11 flex-1 py-1 text-[15px] leading-5 text-foreground"
                        />
                        {searching ? <Spinner size="small" /> : null}
                        {destination && !searching ? (
                          <Icon as={Check} size={18} color={COLORS.success} />
                        ) : null}
                      </View>
                    </FieldFrame>
                  ) : null}
                  {searchEnabled && destinations.length > 0 ? (
                    <View className="-mt-1 overflow-hidden rounded-md border border-border bg-white">
                      {destinations.map((row, index) => (
                        <Pressable
                          key={row.id}
                          accessibilityRole="button"
                          onPress={() => {
                            Keyboard.dismiss();
                            setDestination(row);
                            setDestinationQuery('');
                            setDestinations([]);
                            setDestIssue(null);
                            clearFieldError('destination');
                            const region = destinationRegion(row);
                            if (regionFromDestination) {
                              // The row is the source of the region; what it lacks is typed.
                              setCity(region.city ?? '');
                              setProvince(region.state ?? '');
                              setPostal(region.postal_code ?? '');
                              setRegionEditable(!region.city || !region.postal_code);
                            } else {
                              setCity(region.city ?? city);
                              setProvince(region.state ?? province);
                              setPostal(region.postal_code ?? postal);
                            }
                          }}
                          android_ripple={ripple.row}
                          className={cn(
                            'min-h-11 flex-row items-start gap-2 px-3 py-2.5 active:bg-om-surface',
                            index < destinations.length - 1 && 'border-b border-border'
                          )}>
                          <Icon as={MapPin} size={14} className="mt-0.5 text-muted-foreground" />
                          <Text className="flex-1 text-[13px] leading-5">{row.label}</Text>
                        </Pressable>
                      ))}
                    </View>
                  ) : null}
                  {!regionFromDestination || regionEditable ? (
                    <>
                      <Field
                        ref={cityRef}
                        label="Kota / kabupaten"
                        value={city}
                        onChangeText={(value) => {
                          setCity(value);
                          clearFieldError('city');
                        }}
                        error={fieldErrors.city}
                        placeholder="Contoh: Jakarta Selatan"
                        autoComplete="postal-address-locality"
                        autoCapitalize="words"
                        returnKeyType="next"
                        submitBehavior="submit"
                        onSubmitEditing={() => provinceRef.current?.focus()}
                      />
                      <View className="flex-row gap-2.5">
                        <View className="flex-1">
                          <Field
                            ref={provinceRef}
                            label="Provinsi"
                            value={province}
                            onChangeText={(value) => {
                              setProvince(value);
                              clearFieldError('state');
                            }}
                            error={fieldErrors.state}
                            placeholder="Contoh: DKI Jakarta"
                            autoComplete="postal-address-region"
                            autoCapitalize="words"
                            returnKeyType="next"
                            submitBehavior="submit"
                            onSubmitEditing={() => postalRef.current?.focus()}
                          />
                        </View>
                        <View className="w-32">
                          <Field
                            ref={postalRef}
                            label="Kode pos"
                            value={postal}
                            onChangeText={(value) => {
                              setPostal(value.replace(/\D/g, '').slice(0, 5));
                              clearFieldError('postal_code');
                            }}
                            error={fieldErrors.postal_code}
                            placeholder="12120"
                            keyboardType="number-pad"
                            autoComplete="postal-code"
                            returnKeyType="done"
                            onSubmitEditing={() => Keyboard.dismiss()}
                          />
                        </View>
                      </View>
                    </>
                  ) : null}
                  {addressBanner}
                  <Button
                    loading={busy === 'address'}
                    onPress={() => void saveAddress()}
                    className="min-h-11 rounded-md">
                    <Text className="text-[14px] font-medium">Simpan & hitung ongkir</Text>
                  </Button>
                </View>
              ) : null}
            </View>
          ) : null}
        </Section>

        {/* Items */}
        <Section title="OceanMall Official" icon={Store}>
          {checkout.cart.lines.map((line) => (
            <View key={line.id} className="mb-3 flex-row gap-3 last:mb-0">
              <ProductImage
                uri={mediaUrl(line.thumbnail)}
                width={60}
                height={60}
                radius={6}
                contentFit="cover"
              />
              <View className="flex-1">
                <Text className="text-[13px] leading-5" numberOfLines={2}>
                  {line.name}
                </Text>
                {line.variant ? (
                  <Text className="text-[12px] text-muted-foreground">{line.variant}</Text>
                ) : null}
                <Text className="mt-0.5 text-[13px] font-bold">
                  {line.quantity} × {formatMoney(line.unit_price, currency)}
                </Text>
              </View>
            </View>
          ))}
        </Section>

        {/* Courier */}
        <View onLayout={onCourierLayout}>
          <Section title="Pilih pengiriman" icon={Truck}>
            {ratesLoading ? (
              <CourierSkeleton />
            ) : isSplitShipment ? (
              <View className="gap-4">
                <Text className="text-[12px] text-muted-foreground">
                  Pesanan dikirim dari {allocation.length} gudang. Pilih kurir untuk tiap paket:
                </Text>
                {checkout.shipping_rates_hint ? (
                  <View
                    accessibilityRole="alert"
                    className="flex-row items-start gap-2 rounded-md bg-om-warning-soft px-3 py-2.5">
                    <Icon as={CircleAlert} size={15} className="mt-0.5 text-om-warning" />
                    <Text className="flex-1 text-[12px] leading-4 text-om-warning">
                      {checkout.shipping_rates_hint}
                    </Text>
                  </View>
                ) : null}
                {allocation.map((shipment, idx) => {
                  const invKey = String(shipment.inventory_id);
                  const pkgRates = checkout.shipping_rates_by_shipment?.[invKey] ?? [];
                  const pickedCode = selectedRatesByShipment[invKey] ?? null;
                  return (
                    <View
                      key={shipment.inventory_id}
                      className="gap-1.5 border-t border-border pt-3 first:border-t-0 first:pt-0">
                      <Text className="text-[13px] font-bold text-foreground">
                        Paket {idx + 1} · {shipment.inventory_name}
                      </Text>
                      {pkgRates.length === 0 ? (
                        <Text className="text-[12px] text-muted-foreground">
                          Kurir belum tersedia untuk paket ini.
                        </Text>
                      ) : (
                        pkgRates.map((rate) => {
                          const code = String(rate.service_code);
                          const codStatus = rateCodStatus(rate);
                          return (
                            <OptionCard
                              key={`${invKey}:${code}`}
                              selected={pickedCode === code}
                              disabled={busy !== null}
                              loading={
                                busy === 'rate' && busyRate === `${shipment.inventory_id}:${code}`
                              }
                              onPress={() =>
                                void chooseRateForShipment(shipment.inventory_id, rate)
                              }
                              icon={<LogoImage uri={rate.carrier_logo} fallback={Truck} />}
                              title={rate.carrier_name ?? rate.carrier_code ?? rate.service_name}
                              badge={
                                codStatus === null ? undefined : (
                                  <StatusPill
                                    label={codStatus ? 'Bisa COD' : 'Tidak bisa COD'}
                                    tone={codStatus ? 'success' : 'muted'}
                                  />
                                )
                              }
                              badgeLabel={
                                codStatus === null
                                  ? undefined
                                  : codStatus
                                    ? 'Bisa COD'
                                    : 'Tidak bisa COD'
                              }
                              subtitle={[rate.service_name, etaLabel(rate.estimated_days)]
                                .filter(Boolean)
                                .join(' · ')}
                              trailing={
                                <Text className="text-[14px] font-bold">
                                  {formatMoney(rate.amount, currency)}
                                </Text>
                              }
                            />
                          );
                        })
                      )}
                    </View>
                  );
                })}
              </View>
            ) : (checkout.shipping_rates ?? []).length === 0 ? (
              address && checkout.shipping_rates_hint ? (
                <View
                  accessibilityRole="alert"
                  className="flex-row items-start gap-2 rounded-md bg-om-warning-soft px-3 py-2.5">
                  <Icon as={CircleAlert} size={15} className="mt-0.5 text-om-warning" />
                  <Text className="flex-1 text-[12px] leading-4 text-om-warning">
                    {checkout.shipping_rates_hint}
                  </Text>
                </View>
              ) : (
                <Text className="text-[13px] text-muted-foreground">
                  {resolveEmptyShippingHint({
                    addressPresent: Boolean(address),
                    searchEnabled,
                    shippingRatesHint: checkout.shipping_rates_hint,
                  })}
                </Text>
              )
            ) : (
              checkout.shipping_rates.map((rate) => {
                const code = String(rate.service_code);
                const codStatus = rateCodStatus(rate);
                return (
                  <OptionCard
                    key={code}
                    selected={selectedRate === code}
                    disabled={busy !== null}
                    loading={busy === 'rate' && busyRate === code}
                    onPress={() => void chooseRate(rate)}
                    icon={<LogoImage uri={rate.carrier_logo} fallback={Truck} />}
                    // The title is one line, so the service goes first in the subtitle (two
                    // lines) where it is never cut off.
                    title={rate.carrier_name ?? rate.carrier_code ?? rate.service_name}
                    badge={
                      codStatus === null ? undefined : (
                        <StatusPill
                          label={codStatus ? 'Bisa COD' : 'Tidak bisa COD'}
                          tone={codStatus ? 'success' : 'muted'}
                        />
                      )
                    }
                    badgeLabel={
                      codStatus === null ? undefined : codStatus ? 'Bisa COD' : 'Tidak bisa COD'
                    }
                    subtitle={[rate.service_name, etaLabel(rate.estimated_days)]
                      .filter(Boolean)
                      .join(' · ')}
                    trailing={
                      <Text className="text-[14px] font-bold">
                        {formatMoney(rate.amount, currency)}
                      </Text>
                    }
                  />
                );
              })
            )}
          </Section>
        </View>

        {/* Payment */}
        <Section title="Metode pembayaran" icon={CreditCard}>
          {(checkout.payment_methods ?? []).length === 0 ? (
            <Text className="text-[13px] text-muted-foreground">
              Metode pembayaran belum tersedia.
            </Text>
          ) : null}
          {(checkout.payment_methods ?? []).map((method: PaymentMethodOption) => {
            const disabledReason = paymentDisabledReason(method, {
              amount: payable,
              currency,
              ratesSupportCod,
            });
            const isQris = /qris/i.test(method.title) || method.payment_type === 'qris';
            return (
              <OptionCard
                key={method.id}
                selected={selectedPayment === method.id}
                disabled={disabledReason !== null || busy !== null}
                // Only a method that is out of range or unsupported for good is dimmed; a busy list is not.
                disabledDim={disabledReason !== null}
                onPress={() => setSelectedPayment(method.id)}
                icon={<LogoImage uri={method.logo} fallback={isQris ? QrCode : Landmark} />}
                title={method.title}
                subtitle={
                  disabledReason
                    ? null
                    : method.driver === 'manual'
                      ? // The store confirms these by hand: the method's own note (COD), else none.
                        method.description?.trim() || null
                      : isQris
                        ? 'Scan dari aplikasi bank atau e-wallet mana saja'
                        : 'Verifikasi otomatis setelah transfer'
                }
                note={disabledReason}
              />
            );
          })}
        </Section>

        {/* Breakdown */}
        <Section title="Rincian pembayaran" icon={Receipt}>
          {review ? (
            <View className="mb-2 rounded-md border border-border px-2.5 py-2">
              <Text className="text-[12px] font-medium text-muted-foreground">Dikirim ke</Text>
              <Text className="mt-1 text-[13px] font-bold">
                {review.receiver}
                <Text className="text-[12px] font-normal text-muted-foreground">
                  {review.phone ? ` · ${review.phone}` : ''}
                </Text>
              </Text>
              <Text className="text-[12px] leading-5">{review.street}</Text>
              {review.region ? (
                <Text className="text-[12px] leading-5 text-muted-foreground">{review.region}</Text>
              ) : null}
              {review.courier ? (
                <Text className="mt-1 text-[12px] leading-5">Kurir: {review.courier}</Text>
              ) : null}
            </View>
          ) : null}
          {checkout.cart.coupon_code ? (
            <View className="mb-1 flex-row items-center justify-between rounded-md border border-border bg-secondary/40 px-2.5 py-1.5">
              <Text className="flex-1 text-[12px] font-medium text-foreground" numberOfLines={1}>
                Kupon: {checkout.cart.coupon_code}
                {discount <= 0 ? ' (belum memenuhi syarat)' : ''}
              </Text>
              <Pressable
                onPress={() => void removeCoupon()}
                disabled={busy !== null}
                accessibilityRole="button"
                accessibilityLabel="Hapus kupon"
                className="ml-2 px-1.5 py-0.5">
                <Text className="text-[12px] font-bold text-destructive">
                  {busy === 'coupon' ? 'Menghapus…' : 'Hapus'}
                </Text>
              </Pressable>
            </View>
          ) : null}
          <SummaryRow
            label={`Total harga (${itemCount} barang)`}
            value={formatMoney(checkout.cart.totals.subtotal, currency)}
          />
          {discount > 0 ? (
            <SummaryRow
              label="Diskon promo"
              value={`−${formatMoney(discount, currency)}`}
              valueClassName="text-om-success"
            />
          ) : null}
          {!taxInclusive && tax > 0 ? (
            <SummaryRow label="Pajak" value={formatMoney(tax, currency)} />
          ) : null}
          {priceLoading ? (
            <SummaryRowSkeleton label="Ongkos kirim" />
          ) : (
            <SummaryRow
              label="Ongkos kirim"
              value={
                checkout.shipping_option ? formatMoney(shippingAmount, currency) : 'Pilih kurir'
              }
              valueClassName={checkout.shipping_option ? undefined : 'text-muted-foreground'}
            />
          )}
          <View className="my-1.5 h-px bg-border" />
          {priceLoading ? (
            <SummaryRowSkeleton label="Total tagihan" strong />
          ) : (
            <SummaryRow label="Total tagihan" value={formatMoney(payable, currency)} strong />
          )}
        </Section>
      </ScrollView>

      <StickyBar>
        {orderError ? <ErrorBanner message={orderError} className="mx-0 mb-2.5 mt-0" /> : null}
        <View className="flex-row items-center gap-3">
          <View className="min-w-0 flex-1">
            <Text className="text-[12px] text-muted-foreground">Total tagihan</Text>
            {priceLoading ? (
              <Skeleton className="mt-0.5 h-[22px] w-28" />
            ) : (
              <Text
                style={{ fontVariant: ['tabular-nums'] }}
                className="text-[18px] font-bold text-om-navy"
                numberOfLines={1}>
                {formatMoney(payable, currency)}
              </Text>
            )}
          </View>
          <Button
            disabled={!canPlace}
            loading={busy === 'order'}
            onPress={() => void placeOrder()}
            className="min-h-11 rounded-md px-6">
            <Text className="text-[14px] font-medium">Buat pesanan</Text>
          </Button>
        </View>
        {/* One slot for the hint and the trust line, so the bar never changes height. */}
        <View className="mt-1.5 min-h-4 flex-row items-center gap-1">
          {!canPlace && busy === null ? (
            <Text className="text-[12px] text-muted-foreground">
              {!address
                ? 'Isi alamat pengiriman'
                : (isSplitShipment ? !allSplitRatesSelected || !selectedRate : !selectedRate)
                  ? 'Pilih kurir pengiriman'
                  : 'Pilih metode pembayaran'}{' '}
              untuk melanjutkan.
            </Text>
          ) : (
            <>
              <Icon as={ShieldCheck} size={11} className="text-muted-foreground" />
              <Text className="text-[12px] text-muted-foreground">
                {chosenMethod?.driver === 'manual' ||
                !(checkout.payment_methods ?? []).some((m) => m.driver !== 'manual')
                  ? 'Transaksi aman & tercatat resmi'
                  : 'Pembayaran aman via bank & QRIS'}
              </Text>
            </>
          )}
        </View>
      </StickyBar>
    </>
  );

  return (
    <Screen title="Checkout" surface>
      {/* iOS swipe-back is native and skips the Back guard, so it is off while ordering. */}
      <Stack.Screen options={{ gestureEnabled: busy !== 'order' }} />
      {Platform.OS === 'android' ? (
        <KeyboardAvoider>{body}</KeyboardAvoider>
      ) : (
        <View style={{ flex: 1 }}>{body}</View>
      )}
    </Screen>
  );
}

/** Two courier-shaped placeholders, shown while the quotes for a new address are fetched. */
function CourierSkeleton() {
  return (
    <View accessibilityLiveRegion="polite">
      <Text className="absolute h-px w-px opacity-0">Memuat pilihan kurir…</Text>
      {[0, 1].map((index) => (
        <View
          key={index}
          className="mb-2 flex-row items-center gap-3 rounded-md border border-border p-3 last:mb-0">
          <Skeleton className="size-10 rounded-sm" />
          <View className="flex-1 gap-1.5">
            <Skeleton className="h-4 w-32" />
            <Skeleton className="h-3 w-24" />
          </View>
          <Skeleton className="h-4 w-16" />
        </View>
      ))}
    </View>
  );
}

/** SummaryRow with a placeholder where the amount goes, while a courier is being applied. */
function SummaryRowSkeleton({ label, strong = false }: { label: string; strong?: boolean }) {
  return (
    <View className="flex-row items-center justify-between py-1">
      <Text
        className={cn('flex-1 pr-3 text-[13px]', strong ? 'font-bold' : 'text-muted-foreground')}>
        {label}
      </Text>
      <Skeleton className="h-4 w-20" />
    </View>
  );
}
