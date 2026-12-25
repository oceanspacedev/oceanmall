/** A picked file: where it is on the device, the name to upload it as and its MIME type. */
export type UploadFile = { uri: string; name: string; type: string };

/** A file part for FormData that the app's fetch can send (see uploadPart). */
export type UploadPart = { name: string; type: string; bytes(): Promise<Uint8Array> };

/**
 * A picked file as a FormData file part. Since SDK 56 the global fetch is expo/fetch, whose
 * FormData encoder reads a file part through `bytes()` (as it reads expo-file-system's File) and
 * throws on React Native's `{ uri, name, type }` object before anything is sent. The part keeps
 * the picked file's name and type, which File would replace with its cache file name.
 */
export function uploadPart(
  file: UploadFile,
  read: (uri: string) => Promise<Uint8Array>
): UploadPart {
  return { name: file.name, type: file.type, bytes: () => read(file.uri) };
}
