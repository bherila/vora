import { render } from '@testing-library/react';

import { AttachPhoto } from './Photos';

test('the device picker offers every photo type the media allowlist accepts', () => {
  const { container } = render(<AttachPhoto recipient="Sam" onSend={jest.fn()} disabled={false} />);
  const accepted = container.querySelector('input[type="file"]')?.getAttribute('accept')?.split(',');
  // config/media.php photo.mime_types; chat attachments use the same allowlist.
  expect(accepted).toEqual(expect.arrayContaining(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif', 'image/heic', 'image/heif', 'video/*']));
});
