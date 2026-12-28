/**
 * Same limits as the return API (`evidence` max 5 files, 5 MB each, jpg/png/webp/pdf). The
 * payment proof API takes one file of the same size and types.
 */
export const RETURN_EVIDENCE_MAX_FILES = 5;
export const RETURN_EVIDENCE_MAX_BYTES = 5 * 1024 * 1024;
/** Up to 25 MB over a phone connection: far longer than the default request timeout. */
export const RETURN_UPLOAD_TIMEOUT_MS = 60_000;

const EXTENSIONS: Record<string, string> = {
  'image/jpeg': 'jpg',
  'image/png': 'png',
  'image/webp': 'webp',
};

/** A picked photo to upload (lib/upload.ts turns it into a FormData part). */
export type EvidencePhoto = { uri: string; name: string; type: string };

/** The fields of an expo-image-picker asset that matter here. */
export type PickedImage = {
  uri: string;
  fileName?: string | null;
  mimeType?: string | null;
  fileSize?: number | null;
};

export type EvidenceSkips = { tooLarge: number; unsupported: number; overLimit: number };

function mimeOf(image: PickedImage): string | null {
  const declared = image.mimeType?.toLowerCase().replace('image/jpg', 'image/jpeg');
  if (declared) {
    return declared;
  }
  const extension = /\.([a-z0-9]+)(?:\?|$)/i.exec(image.fileName ?? image.uri)?.[1]?.toLowerCase();
  if (extension === 'jpg' || extension === 'jpeg') {
    return 'image/jpeg';
  }

  return extension === 'png' || extension === 'webp' ? `image/${extension}` : null;
}

/**
 * Adds picked photos to the ones already chosen: formats the API refuses (HEIC, ...) and files
 * over 5 MB are left out, and nothing past the fifth photo is kept. `skipped` says what was left
 * out, for evidenceSkippedMessage. A photo without a file name is named `<fallbackName>-<n>`.
 */
export function addEvidencePhotos(
  current: EvidencePhoto[],
  picked: PickedImage[],
  fallbackName = 'retur'
): { photos: EvidencePhoto[]; skipped: EvidenceSkips } {
  const photos = [...current];
  const skipped: EvidenceSkips = { tooLarge: 0, unsupported: 0, overLimit: 0 };

  for (const image of picked) {
    const type = mimeOf(image);
    const extension = type ? EXTENSIONS[type] : undefined;
    if (!type || !extension) {
      skipped.unsupported += 1;
      continue;
    }
    if ((image.fileSize ?? 0) > RETURN_EVIDENCE_MAX_BYTES) {
      skipped.tooLarge += 1;
      continue;
    }
    if (photos.length >= RETURN_EVIDENCE_MAX_FILES) {
      skipped.overLimit += 1;
      continue;
    }
    const base = (image.fileName ?? '').replace(/\.[^.]*$/, '').replace(/[^A-Za-z0-9_-]+/g, '-');
    photos.push({
      uri: image.uri,
      name: `${base || `${fallbackName}-${photos.length + 1}`}.${extension}`,
      type,
    });
  }

  return { photos, skipped };
}

/** One sentence about the photos addEvidencePhotos left out, or null when none were. */
export function evidenceSkippedMessage(skipped: EvidenceSkips): string | null {
  const parts: string[] = [];
  if (skipped.unsupported > 0) {
    parts.push(`${skipped.unsupported} foto bukan JPG, PNG, atau WEBP`);
  }
  if (skipped.tooLarge > 0) {
    parts.push(`${skipped.tooLarge} foto lebih dari 5 MB`);
  }
  if (skipped.overLimit > 0) {
    parts.push(`${skipped.overLimit} foto melebihi batas ${RETURN_EVIDENCE_MAX_FILES} foto`);
  }

  return parts.length > 0 ? `Tidak ditambahkan: ${parts.join(', ')}.` : null;
}
