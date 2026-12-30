import { EmptyState } from '@/components/empty-state';
import { ErrorBanner } from '@/components/error-banner';
import { ProductGrid } from '@/components/product-grid';
import { ProductImage } from '@/components/product-image';
import { SalePrice } from '@/components/sale-price';
import { CART_HREF, HeaderIconButton, Screen } from '@/components/screen';
import { QtyStepper, Section, StickyBar } from '@/components/shop';
import { SectionSkeleton } from '@/components/skeletons';
import { formatRating, Stars } from '@/components/stars';
import { Button } from '@/components/ui/button';
import { Icon } from '@/components/ui/icon';
import { Skeleton } from '@/components/ui/skeleton';
import { Text } from '@/components/ui/text';
import {
  api,
  ApiError,
  errorMessage,
  reportReview,
  type Cart,
  type Product,
  type ProductReview,
} from '@/lib/api';
import { useAuth } from '@/lib/auth';
import { pickedBundleLines } from '@/lib/bundle-helpers';
import { useCart } from '@/lib/cart';
import { buyNowBody, buyNowRefusalReloadsCart } from '@/lib/checkout-helpers';
import { WEB_URL } from '@/lib/config';
import { confirmAlert } from '@/lib/confirm';
import { formatCount, formatMoney, formatRelative, mediaUrl, stripHtml } from '@/lib/format';
import { useReloadOnReconnect } from '@/lib/network';
import { COLORS } from '@/lib/theme';
import { toast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import { useLocalSearchParams, useRouter } from 'expo-router';
import {
  ChevronRight,
  ChevronUp,
  CircleAlert,
  CreditCard,
  PackageCheck,
  Plus,
  Share2,
  Star,
  Truck,
} from 'lucide-react-native';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
  NativeScrollEvent,
  NativeSyntheticEvent,
  Platform,
  Pressable,
  ScrollView,
  Share,
  useWindowDimensions,
  View,
} from 'react-native';

/** Mirrors CustomerCart::MAX_LINE_QUANTITY on the API. */
const MAX_LINE_QUANTITY = 10;
/** Reviews shown before "Lihat semua ulasan". */
const REVIEW_PREVIEW_COUNT = 3;
/** Past this many photos the dots turn into noise, so only the "1/N" counter is shown. */
const MAX_GALLERY_DOTS = 8;
/** The toast's default distance above the bottom edge, which clears this page's bar. */
const TOAST_OFFSET = 72;
/** Extra distance for the add-to-cart toast when the bar carries its "Maks." hint row. */
const HINT_ROW_OFFSET = 24;
/** Reasons offered by "Laporkan" on a review; sent to the API as given. */
const REPORT_REASONS = ['Kata-kata tidak pantas', 'Spam atau iklan', 'Tidak sesuai produk'];
/** Description lines shown before "Lihat selengkapnya". */
const DESCRIPTION_PREVIEW_LINES = 5;

export default function ProductScreen() {
  const { slug } = useLocalSearchParams<{ slug: string }>();
  const { cart, applyCart, refreshShown } = useCart();
  const { user } = useAuth();
  const router = useRouter();
  const { width } = useWindowDimensions();
  const [product, setProduct] = useState<Product | null>(null);
  const [selectedOptions, setSelectedOptions] = useState<Record<number, number>>({});
  const [variantId, setVariantId] = useState<number | null>(null);
  const [qty, setQty] = useState(1);
  const [imageIndex, setImageIndex] = useState(0);
  const [loading, setLoading] = useState(true);
  const [attempt, setAttempt] = useState(0);
  const [loadError, setLoadError] = useState<{ message: string; missing: boolean } | null>(null);
  const [busy, setBusy] = useState<'cart' | 'buy' | null>(null);
  const adding = useRef(false);
  const lastTap = useRef({ button: '', at: 0 });
  const [error, setError] = useState<string | null>(null);
  const [expanded, setExpanded] = useState(false);
  // Measured from an unclamped copy of the description: font scale decides the line count.
  const [canExpand, setCanExpand] = useState(false);
  const [showAllReviews, setShowAllReviews] = useState(false);
  const [reporting, setReporting] = useState<number | null>(null);
  const galleryRef = useRef<ScrollView>(null);

  /** "Laporkan" on a review: needs an account, asks for a reason, then hides the review here. */
  function askToReport(review: ProductReview) {
    if (!user) {
      router.push({ pathname: '/login', params: { redirect: `/product/${slug}` } });
      return;
    }
    const send = (reason: string) => {
      setReporting(review.id);
      reportReview(review.id, reason)
        .then(() => {
          setProduct((current) => {
            if (!current?.reviews) {
              return current;
            }
            return {
              ...current,
              reviews: {
                ...current.reviews,
                items: current.reviews.items.filter((item) => item.id !== review.id),
                count: Math.max(0, current.reviews.count - 1),
              },
            };
          });
          toast.show({ tone: 'success', message: 'Terima kasih, laporanmu sudah kami terima' });
        })
        .catch((e) => toast.show({ tone: 'error', message: errorMessage(e) }))
        .finally(() => setReporting(null));
    };
    const reasons = REPORT_REASONS.map((reason) => ({ text: reason, onPress: () => send(reason) }));
    confirmAlert('Laporkan ulasan ini?', 'Ulasan disembunyikan sampai tim OceanMall meninjaunya.', [
      ...reasons,
      { text: 'Batal', style: 'cancel' },
    ]);
  }

  useEffect(() => {
    if (!slug) {
      return;
    }
    // A slow answer for a previous slug (or an earlier attempt) must not overwrite a newer one.
    let active = true;
    setLoading(true);
    setLoadError(null);
    api<{ data: Product }>(`/catalog/products/${slug}`)
      .then((res) => {
        if (!active) {
          return;
        }
        setProduct(res.data);
        const variants = res.data.variants ?? [];
        const available = variants.find(
          (variant) =>
            variant.stock == null || variant.stock > 0 || Boolean(variant.allow_backorder)
        );
        const picked = available ?? variants[0] ?? null;
        setVariantId(picked?.id ?? null);
        if (picked && res.data.options?.hasStructuredAttributes) {
          const entry = Object.values(res.data.options.variantMap).find((v) => v.id === picked.id);
          if (entry) {
            const initial: Record<number, number> = {};
            res.data.options.productOptions.forEach((opt) => {
              const matched = opt.values.find((val) => entry.values.includes(val.id));
              if (matched) {
                initial[opt.id] = matched.id;
              }
            });
            setSelectedOptions(initial);
          }
        }
        setImageIndex(0);
        setQty(1);
      })
      .catch((e) => {
        if (!active) {
          return;
        }
        setLoadError({
          message: errorMessage(e, 'Produk tidak ditemukan'),
          missing: e instanceof ApiError && e.status === 404,
        });
      })
      .finally(() => {
        if (active) {
          setLoading(false);
        }
      });

    return () => {
      active = false;
    };
  }, [slug, attempt]);

  useReloadOnReconnect(loadError !== null && !loadError.missing, () =>
    setAttempt((count) => count + 1)
  );

  const images = useMemo(() => {
    if (!product) {
      return [];
    }
    // The selected variant's own photo leads the gallery when it has one.
    const variants = product.variants ?? [];
    const variantThumbnail = variants.find((variant) => variant.id === variantId)?.thumbnail;
    const urls = [
      variantThumbnail,
      product.thumbnail,
      ...(product.images ?? []).map((image) => image.url),
    ]
      .map((url) => mediaUrl(url))
      .filter((url): url is string => Boolean(url));
    return [...new Set(urls)];
  }, [product, variantId]);

  async function addToCart(next: 'stay' | 'checkout', toastOffset?: number) {
    // The second tap of a double tap lands before `busy` renders, or after the server answered
    // (150 ms on a fast line): it adds nothing. As on the website, 600 ms later is a new tap, and
    // so is one on the other button or for another variant.
    const button = `${next}:${variantId}`;
    const again = lastTap.current.button === button && Date.now() - lastTap.current.at < 600;
    if (!product || adding.current || again) {
      return;
    }
    adding.current = true;
    lastTap.current = { button, at: Date.now() };
    setBusy(next === 'checkout' ? 'buy' : 'cart');
    setError(null);
    try {
      // "Beli" replaces the cart this screen shows with exactly this product and quantity in one
      // server-side step: a refused buy (stock, price) keeps the cart, and a cart the website or
      // another device changed since it was read is never emptied (buyNowBody()).
      const res =
        next === 'checkout'
          ? await api<{ data: Cart }>('/cart/buy-now', {
              method: 'POST',
              body: JSON.stringify(
                buyNowBody({ productId: product.id, variantId, quantity: qty }, cart)
              ),
            })
          : await api<{ data: Cart }>('/cart/items', {
              method: 'POST',
              body: JSON.stringify({
                product_id: product.id,
                ...(variantId ? { variant_id: variantId } : {}),
                quantity: qty,
              }),
            });
      applyCart(res.data);
      if (next === 'stay') {
        toast.show({
          tone: 'success',
          message: `${qty} barang ditambahkan ke keranjang`,
          action: { label: 'Lihat keranjang', onPress: () => router.push(CART_HREF) },
          duration: 4000,
          ...(toastOffset ? { bottomOffset: toastOffset } : {}),
        });
      }
      if (next === 'checkout') {
        if (!user) {
          router.push({ pathname: '/login', params: { redirect: '/checkout' } });
          return;
        }
        router.push('/checkout');
      }
    } catch (e) {
      setError(errorMessage(e, 'Gagal menambah ke keranjang'));
      if (next === 'checkout' && buyNowRefusalReloadsCart(e)) {
        // The cart changed since this screen showed it (409): show what it holds now, so a retry
        // names it, through a read that merges and creates nothing. A stock or price refusal
        // changed nothing, and the screen keeps the cart it shows.
        refreshShown().catch(() => undefined);
      }
    } finally {
      adding.current = false;
      setBusy(null);
    }
  }

  function onGalleryScroll(event: NativeSyntheticEvent<NativeScrollEvent>) {
    const next = Math.round(event.nativeEvent.contentOffset.x / width);
    if (next !== imageIndex) {
      setImageIndex(next);
    }
  }

  if (loading) {
    return <Screen title="Produk" showCart surface loading={<ProductSkeleton width={width} />} />;
  }

  if (!product) {
    return (
      <Screen title="Produk" showCart>
        {loadError?.missing ? (
          <EmptyState
            icon={CircleAlert}
            title="Produk tidak ditemukan"
            message="Produk ini sudah tidak tersedia atau tautannya salah."
            actionLabel="Kembali belanja"
            onAction={() => router.dismissTo('/(tabs)')}
          />
        ) : (
          <EmptyState
            tone="error"
            title="Produk belum bisa dimuat"
            message={loadError?.message ?? 'Produk tidak ditemukan'}
            actionLabel="Coba lagi"
            onAction={() => setAttempt((value) => value + 1)}
          />
        )}
      </Screen>
    );
  }

  const variants = product.variants ?? [];
  const selectedVariant = variants.find((variant) => variant.id === variantId);
  const price = selectedVariant?.price ?? product.price;
  const compare = selectedVariant ? selectedVariant.compare_price : product.compare_price;
  const unpriced = price == null || price <= 0;
  const stock = selectedVariant ? (selectedVariant.stock ?? null) : (product.stock ?? null);
  const allowBackorder = Boolean(
    selectedVariant
      ? (selectedVariant.allow_backorder ?? product.allow_backorder)
      : product.allow_backorder
  );
  const soldOut = stock !== null && stock < 1 && !allowBackorder;
  const unavailable = soldOut || unpriced;
  const maxQty = allowBackorder
    ? MAX_LINE_QUANTITY
    : Math.max(1, Math.min(MAX_LINE_QUANTITY, stock ?? MAX_LINE_QUANTITY));
  const atMaxQty = !soldOut && !allowBackorder && qty >= maxQty;
  const reviews = product.reviews;
  const bundleLines = pickedBundleLines(product, variantId);

  function pickOptionValue(attrId: number, valueId: number) {
    const next = { ...selectedOptions, [attrId]: valueId };
    setSelectedOptions(next);
    setError(null);
    if (product?.options?.hasStructuredAttributes) {
      const opts = product.options.productOptions;
      if (Object.keys(next).length === opts.length) {
        const key = Object.values(next)
          .sort((a, b) => a - b)
          .join('-');
        const resolvedId = product.options.variantIndex[key] ?? null;
        if (resolvedId) {
          setVariantId(resolvedId);
          const v = variants.find((item) => item.id === resolvedId);
          if (v?.thumbnail || selectedVariant?.thumbnail) {
            galleryRef.current?.scrollTo({ x: 0, animated: false });
            setImageIndex(0);
          }
        }
      }
    }
  }
  const reviewItems = reviews?.items ?? [];
  const description = stripHtml(product.description);

  // The shared link opens the web storefront (universal links are a follow-up). Without a
  // configured web host the message goes out as text only rather than with a made-up address.
  const url = WEB_URL ? `${WEB_URL}/shop/${encodeURIComponent(product.slug)}` : '';
  const text =
    price != null
      ? `${product.name} - ${formatMoney(price, product.currency)} di OceanMall`
      : `${product.name} di OceanMall`;

  const share = async () => {
    try {
      // The link goes in exactly one field: iOS appends `url` to the message by itself.
      await Share.share(
        Platform.OS === 'ios'
          ? { message: text, ...(url ? { url } : {}) }
          : { title: product.name, message: url ? `${text}\n${url}` : text }
      );
    } catch {
      // The sheet failed to open: nothing useful to tell the shopper.
    }
  };

  return (
    <Screen
      title={product.name}
      showCart
      surface
      rightExtra={
        <HeaderIconButton icon={Share2} label="Bagikan produk" onPress={() => void share()} />
      }>
      <View className="flex-1">
        <ScrollView className="flex-1" contentContainerClassName="pb-4">
          {/* Gallery */}
          <View style={{ height: width, backgroundColor: COLORS.white }}>
            {images.length > 0 ? (
              <ScrollView
                ref={galleryRef}
                horizontal
                pagingEnabled
                nestedScrollEnabled
                scrollsToTop={false}
                showsHorizontalScrollIndicator={false}
                onMomentumScrollEnd={onGalleryScroll}
                style={{ flex: 1 }}>
                {images.map((uri, index) => (
                  <ProductImage
                    key={uri}
                    uri={uri}
                    width={width}
                    height={width}
                    contentFit="contain"
                    recyclingKey={uri}
                    priority={index === 0 ? 'high' : undefined}
                    alt={`Foto ${index + 1} dari ${images.length}: ${product.name}`}
                  />
                ))}
              </ScrollView>
            ) : (
              <View className="flex-1 items-center justify-center">
                <Text className="text-sm text-muted-foreground">Tidak ada foto</Text>
              </View>
            )}
            {images.length > 1 ? (
              <>
                {images.length <= MAX_GALLERY_DOTS ? (
                  <View
                    pointerEvents="none"
                    accessibilityElementsHidden
                    importantForAccessibility="no-hide-descendants"
                    className="absolute inset-x-0 bottom-3 flex-row justify-center gap-1.5">
                    {images.map((uri, index) => (
                      <View
                        key={uri}
                        className={cn(
                          'size-1.5 rounded-full',
                          index === imageIndex ? 'bg-om-navy' : 'bg-om-navy/25'
                        )}
                      />
                    ))}
                  </View>
                ) : null}
                <View
                  accessibilityElementsHidden
                  importantForAccessibility="no-hide-descendants"
                  className="absolute bottom-3 right-3 rounded-sm bg-black/55 px-2 py-0.5">
                  <Text className="font-medium text-xs text-white">
                    {imageIndex + 1}/{images.length}
                  </Text>
                </View>
              </>
            ) : null}
          </View>

          {/* Price & title */}
          <View className="bg-white p-4">
            <SalePrice
              price={price}
              compare={compare}
              currency={product.currency}
              size="detail"
              showPercent
            />
            <Text className="mt-2 font-medium text-base">{product.name}</Text>
            <View className="mt-2 flex-row flex-wrap items-center gap-x-3 gap-y-1">
              {reviews && reviews.count > 0 ? (
                <View
                  accessible
                  accessibilityLabel={`Rating ${formatRating(reviews.average)} dari 5, ${reviews.count} ulasan`}
                  className="flex-row items-center gap-1">
                  <Icon as={Star} size={12} color={COLORS.star} fill={COLORS.star} />
                  <Text className="font-medium text-xs">{formatRating(reviews.average)}</Text>
                  <Text className="text-xs text-muted-foreground">({reviews.count} ulasan)</Text>
                </View>
              ) : null}
              {(product.sold_count ?? 0) > 0 ? (
                <Text className="text-xs text-muted-foreground">
                  Terjual {formatCount(product.sold_count)}
                </Text>
              ) : null}
              <Text className="text-xs text-muted-foreground">
                Merek{' '}
                <Text className="font-medium text-xs text-foreground">
                  {product.brand?.name ?? 'OceanMall'}
                </Text>
              </Text>
              {soldOut ? (
                <Text className="font-medium text-xs text-destructive">Stok habis</Text>
              ) : stock !== null && stock <= 5 ? (
                <Text className="font-medium text-xs text-om-sale-text">Tersisa {stock}</Text>
              ) : stock !== null ? (
                <Text className="text-xs text-muted-foreground">Stok {stock}</Text>
              ) : null}
            </View>
          </View>

          {/* Variants */}
          {product.options?.hasStructuredAttributes && product.options.productOptions.length > 0 ? (
            <Section
              title={selectedVariant?.name ? `Pilih opsi: ${selectedVariant.name}` : 'Pilih opsi'}>
              <View className="gap-3">
                {product.options.productOptions.map((opt) => (
                  <View key={opt.id}>
                    <Text className="mb-2 font-medium text-xs text-muted-foreground">
                      {opt.name}
                    </Text>
                    <View className="flex-row flex-wrap gap-2">
                      {opt.values.map((val) => {
                        const active = selectedOptions[opt.id] === val.id;
                        const avail =
                          product.options?.availabilityMatrix?.[opt.id]?.[val.id] ?? true;
                        return (
                          <Pressable
                            key={val.id}
                            accessibilityRole="button"
                            accessibilityState={{ selected: active, disabled: !avail }}
                            onPress={() => {
                              if (!avail) {
                                toast.show({ tone: 'info', message: `${val.value} sedang habis` });
                                return;
                              }
                              pickOptionValue(opt.id, val.id);
                            }}
                            className={cn(
                              'min-h-11 justify-center rounded-md border px-3 py-2 active:opacity-70',
                              !avail
                                ? 'border-dashed border-border bg-white'
                                : active
                                  ? 'border-om-navy bg-om-navy-soft'
                                  : 'border-border bg-white'
                            )}>
                            <Text
                              className={cn(
                                'text-sm',
                                !avail
                                  ? 'text-muted-foreground line-through'
                                  : active
                                    ? 'font-medium text-om-navy'
                                    : 'text-foreground'
                              )}>
                              {val.value}
                            </Text>
                          </Pressable>
                        );
                      })}
                    </View>
                  </View>
                ))}
              </View>
            </Section>
          ) : variants.length > 0 ? (
            <Section
              title={
                selectedVariant?.name ? `Pilih varian: ${selectedVariant.name}` : 'Pilih varian'
              }>
              <View className="flex-row flex-wrap gap-2">
                {variants.map((variant) => {
                  const active = variant.id === variantId;
                  const empty =
                    variant.stock !== null &&
                    variant.stock !== undefined &&
                    variant.stock < 1 &&
                    !variant.allow_backorder &&
                    !product.allow_backorder;
                  const name = variant.name ?? variant.sku ?? `#${variant.id}`;
                  return (
                    <Pressable
                      key={variant.id}
                      // Not `disabled`: a sold-out variant stays reachable so a screen reader can
                      // hear that it is sold out instead of skipping over it.
                      accessibilityRole="button"
                      accessibilityLabel={empty ? `${name}, habis` : name}
                      accessibilityState={{ selected: active, disabled: empty }}
                      hitSlop={{ top: 6, bottom: 6 }}
                      onPress={() => {
                        if (empty) {
                          toast.show({ tone: 'info', message: `${name} sedang habis` });
                          return;
                        }
                        setVariantId(variant.id);
                        setError(null);
                        if (variant.thumbnail || selectedVariant?.thumbnail) {
                          // The gallery's first photo changed: show it.
                          galleryRef.current?.scrollTo({ x: 0, animated: false });
                          setImageIndex(0);
                        }
                        if (variant.stock != null) {
                          setQty((current) =>
                            Math.max(1, Math.min(current, variant.stock ?? current))
                          );
                        }
                      }}
                      className={cn(
                        'min-h-11 flex-row items-center gap-2 rounded-md border px-3 py-2 active:opacity-70',
                        empty
                          ? cn(
                              'border-dashed bg-white',
                              active ? 'border-om-navy' : 'border-border'
                            )
                          : active
                            ? 'border-om-navy bg-om-navy-soft'
                            : 'border-border bg-white'
                      )}>
                      <Text
                        className={cn(
                          'text-sm',
                          empty
                            ? 'text-muted-foreground line-through'
                            : active
                              ? 'font-medium text-om-navy'
                              : 'text-foreground'
                        )}>
                        {name}
                      </Text>
                      {empty ? <Text className="text-xs text-muted-foreground">Habis</Text> : null}
                    </Pressable>
                  );
                })}
              </View>
            </Section>
          ) : null}

          {/* What the picked bundle SKU consists of */}
          {bundleLines.length > 0 ? (
            <Section title="Isi paket">
              <View className="gap-1.5">
                {bundleLines.map((line, index) => (
                  <Text key={`${line}-${index}`} className="text-sm text-foreground">
                    {line}
                  </Text>
                ))}
              </View>
            </Section>
          ) : null}

          {/* Shipping & trust */}
          <Section>
            <View className="gap-3">
              <InfoLine
                icon={Truck}
                title="Pengiriman ke seluruh Indonesia"
                text="Ongkir dan estimasi tiba dihitung saat checkout"
              />
              <InfoLine
                icon={CreditCard}
                title="Pembayaran aman"
                text="Transfer bank, virtual account, dan QRIS"
              />
              <InfoLine
                icon={PackageCheck}
                title="Lacak pesanan dari aplikasi"
                text="Nomor resi dan status pengiriman tampil di halaman pesanan"
              />
            </View>
          </Section>

          {/* Description */}
          {description ? (
            <Section title="Deskripsi produk">
              <View>
                <Text
                  className="text-sm text-foreground"
                  numberOfLines={expanded ? undefined : DESCRIPTION_PREVIEW_LINES}>
                  {description}
                </Text>
                {/* Unclamped, invisible copy: Android's onTextLayout reports only the clamped
                    lines, so the toggle is decided here at the real width and font scale. */}
                <Text
                  pointerEvents="none"
                  accessibilityElementsHidden
                  importantForAccessibility="no-hide-descendants"
                  onTextLayout={(event) =>
                    setCanExpand(event.nativeEvent.lines.length > DESCRIPTION_PREVIEW_LINES)
                  }
                  className="absolute inset-x-0 top-0 text-sm opacity-0">
                  {description}
                </Text>
              </View>
              {canExpand || expanded ? (
                <Pressable
                  accessibilityRole="button"
                  onPress={() => setExpanded((value) => !value)}
                  className="mt-1 min-h-11 justify-center self-start active:opacity-60">
                  <Text className="font-medium text-sm text-om-navy">
                    {expanded ? 'Tampilkan lebih sedikit' : 'Lihat selengkapnya'}
                  </Text>
                </Pressable>
              ) : null}
            </Section>
          ) : null}

          {/* Reviews */}
          <Section title="Ulasan pembeli">
            {reviews && reviews.count > 0 ? (
              <>
                <View className="mb-3 flex-row items-center gap-2">
                  <Text className="font-semibold text-base text-foreground">
                    {formatRating(reviews.average)}
                  </Text>
                  <Stars value={reviews.average} size={16} />
                  <Text className="text-sm text-muted-foreground">{reviews.count} ulasan</Text>
                </View>
                {reviewItems
                  .slice(0, showAllReviews ? reviewItems.length : REVIEW_PREVIEW_COUNT)
                  .map((review) => {
                    const name = review.author_name ?? 'Pembeli';
                    return (
                      <View key={review.id} className="border-t border-border pt-3">
                        <View className="flex-row items-center justify-between gap-2">
                          <Text className="flex-1 font-medium text-sm" numberOfLines={1}>
                            {name}
                          </Text>
                          {review.created_at ? (
                            <Text className="text-xs text-muted-foreground">
                              {formatRelative(review.created_at)}
                            </Text>
                          ) : null}
                        </View>
                        <View className="mt-1 flex-row flex-wrap items-center gap-x-2 gap-y-1">
                          <Stars value={review.rating} size={12} />
                          {review.is_recommended ? (
                            <Text className="text-xs text-muted-foreground">Merekomendasikan</Text>
                          ) : null}
                        </View>
                        {review.title ? (
                          <Text className="mt-2 font-medium text-sm">{review.title}</Text>
                        ) : null}
                        {review.content ? (
                          <Text
                            className={cn(
                              'text-sm text-foreground',
                              review.title ? 'mt-1' : 'mt-2'
                            )}>
                            {review.content}
                          </Text>
                        ) : null}
                        <Pressable
                          accessibilityRole="button"
                          accessibilityLabel={`Laporkan ulasan dari ${name}`}
                          hitSlop={{ top: 6, bottom: 6, left: 4, right: 8 }}
                          disabled={reporting === review.id}
                          onPress={() => askToReport(review)}
                          className="min-h-8 justify-center self-start active:opacity-60">
                          <Text className="text-xs text-muted-foreground">
                            {reporting === review.id ? 'Mengirim…' : 'Laporkan'}
                          </Text>
                        </Pressable>
                      </View>
                    );
                  })}
                {reviewItems.length > REVIEW_PREVIEW_COUNT ? (
                  <Pressable
                    accessibilityRole="button"
                    onPress={() => setShowAllReviews((value) => !value)}
                    className="min-h-11 flex-row items-center justify-center gap-1 border-t border-border active:opacity-60">
                    <Text className="font-medium text-sm text-om-navy">
                      {showAllReviews
                        ? 'Tampilkan lebih sedikit'
                        : // The API sends at most 20 reviews; "semua" only when that is all of them.
                          reviews.count > reviewItems.length
                          ? `Lihat ${reviewItems.length} ulasan teratas`
                          : `Lihat semua ulasan (${reviewItems.length})`}
                    </Text>
                    <Icon
                      as={showAllReviews ? ChevronUp : ChevronRight}
                      size={16}
                      className="text-om-navy"
                    />
                  </Pressable>
                ) : null}
              </>
            ) : (
              <Text className="text-sm text-muted-foreground">
                Belum ada ulasan. Ulasan muncul setelah pembeli menerima pesanannya.
              </Text>
            )}
          </Section>

          {/* Related */}
          {(product.related_products?.length ?? 0) > 0 ? (
            <Section title="Produk terkait" flush className="pb-1">
              <View className="px-4">
                <ProductGrid products={product.related_products ?? []} emptyMessage="" />
              </View>
            </Section>
          ) : null}
        </ScrollView>

        <StickyBar>
          {error ? (
            <ErrorBanner message={error} className="mx-0 mb-2 mt-0" />
          ) : atMaxQty ? (
            <Text className="mb-2 text-xs text-muted-foreground">Maks. {maxQty} per pesanan</Text>
          ) : null}
          <View className="flex-row items-center gap-2">
            <QtyStepper
              value={qty}
              max={maxQty}
              itemLabel={product.name}
              onChange={(value) => {
                setError(null);
                setQty(value);
              }}
            />
            <Button
              variant="outline"
              disabled={unavailable}
              loading={busy === 'cart'}
              onPress={() =>
                void addToCart('stay', atMaxQty ? TOAST_OFFSET + HINT_ROW_OFFSET : undefined)
              }
              className="min-h-11 flex-1 rounded-md border-om-navy px-2">
              <Icon as={Plus} size={16} className="text-om-navy" />
              <Text
                numberOfLines={1}
                adjustsFontSizeToFit
                minimumFontScale={0.85}
                className="shrink font-medium text-sm text-om-navy">
                Keranjang
              </Text>
            </Button>
            <Button
              disabled={unavailable}
              loading={busy === 'buy'}
              onPress={() => void addToCart('checkout')}
              className="min-h-11 flex-1 rounded-md px-2">
              <Text
                numberOfLines={1}
                adjustsFontSizeToFit
                minimumFontScale={0.85}
                className="shrink font-medium text-sm">
                {soldOut ? 'Stok habis' : unpriced ? 'Belum tersedia' : 'Beli sekarang'}
              </Text>
            </Button>
          </View>
        </StickyBar>
      </View>
    </Screen>
  );
}

/** Loading placeholder shaped like the page: gallery, price and title, variant chips, a section. */
function ProductSkeleton({ width }: { width: number }) {
  return (
    <View>
      <Skeleton className="w-full rounded-none" style={{ height: width }} />
      <View className="gap-2 bg-white px-4 py-4">
        <Skeleton className="h-7 w-40" />
        <Skeleton className="h-4 w-full" />
        <Skeleton className="h-4 w-2/3" />
        <Skeleton className="mt-1 h-3 w-32" />
      </View>
      <View className="mt-2 gap-3 bg-white p-4">
        <Skeleton className="h-4 w-28" />
        <View className="flex-row gap-2">
          <Skeleton className="h-11 w-20 rounded-md" />
          <Skeleton className="h-11 w-24 rounded-md" />
          <Skeleton className="h-11 w-16 rounded-md" />
        </View>
      </View>
      <SectionSkeleton />
    </View>
  );
}

function InfoLine({ icon, title, text }: { icon: typeof Truck; title: string; text: string }) {
  return (
    <View className="flex-row gap-3">
      <Icon as={icon} size={16} className="mt-0.5 text-muted-foreground" />
      <View className="flex-1">
        <Text className="text-sm text-foreground">{title}</Text>
        <Text className="text-xs text-muted-foreground">{text}</Text>
      </View>
    </View>
  );
}
