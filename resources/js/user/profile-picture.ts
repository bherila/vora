import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { putToSignedUrl } from '@/media/upload';

interface ProfilePictureUploadResponse { success: boolean; data: { id: number }; upload_url: string; upload_headers: Record<string, string> }
interface ProfilePictureCompleteResponse { success: boolean; data: { upload_status: string } }

/**
 * Uploads the account's profile picture: reserve, put the bytes to the signed
 * URL, then complete. Resolves to the message to show; an admin reviews the
 * image before anyone else sees it.
 */
export async function uploadProfilePicture(
  file: File,
  onProgress: (percent: number) => void,
  signal: AbortSignal,
): Promise<string> {
  const created = await fetchWrapper.post('/api/account/profile-picture', {
    filename: file.name,
    content_type: file.type,
    size: file.size,
  }) as ProfilePictureUploadResponse;
  await putToSignedUrl(created.upload_url, file, created.upload_headers, (fraction) => onProgress(fraction * 100), { signal });
  const completed = await fetchWrapper.post(`/api/account/profile-picture/${created.data.id}/complete`, {}) as ProfilePictureCompleteResponse;

  return completed.data.upload_status === 'ready'
    ? t('Profile picture uploaded and waiting for admin review.')
    : t('Profile picture upload started.');
}
