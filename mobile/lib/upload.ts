import { uploadPart, type UploadFile, type UploadPart } from '@/lib/upload-helpers';
import { File } from 'expo-file-system';

/** A photo from the image picker as a FormData file part, read from the device when sent. */
export function filePart(file: UploadFile): UploadPart {
  return uploadPart(file, (uri) => new File(uri).bytes());
}
