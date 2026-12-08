import { render, screen } from '@testing-library/react';

import { originalDownloadLabel, VideoQualityBadges, videoQualityLabels } from '@/media/VideoQuality';

const uhd60 = { width: 2160, height: 3840, fps: 60, uhd: true, high_frame_rate: true };

describe('video quality badges', () => {
  it('labels 4K and high frame rate separately', () => {
    expect(videoQualityLabels(uhd60)).toEqual(['4K', '60 fps']);
    expect(videoQualityLabels({ ...uhd60, high_frame_rate: false, fps: 30 })).toEqual(['4K']);
    expect(videoQualityLabels({ width: 1920, height: 1080, fps: 120, uhd: false, high_frame_rate: true })).toEqual(['120 fps']);
    expect(videoQualityLabels({ width: 1920, height: 1080, fps: 30, uhd: false, high_frame_rate: false })).toEqual([]);
    expect(videoQualityLabels(null)).toEqual([]);
  });

  it('renders badges with a spoken summary, and nothing for an ordinary video', () => {
    const { container, rerender } = render(<VideoQualityBadges quality={uhd60} overlay />);
    expect(screen.getByText('Original: 4K, 60 fps')).toHaveClass('sr-only');
    expect(screen.getByText('4K')).toHaveAttribute('aria-hidden', 'true');
    rerender(<VideoQualityBadges quality={{ ...uhd60, uhd: false, high_frame_rate: false }} />);
    expect(container).toBeEmptyDOMElement();
  });

  it('describes what the original download is', () => {
    expect(originalDownloadLabel({ type: 'video', size_bytes: 1.2 * 1024 ** 3, video_quality: uhd60 })).toBe('Download original (4K · 60 fps · 1.20 GB)');
    expect(originalDownloadLabel({ type: 'video', size_bytes: 5 * 1024 ** 2, video_quality: null })).toBe('Download original (5.00 MB)');
    expect(originalDownloadLabel({ type: 'photo', size_bytes: 5, video_quality: null })).toBe('Download');
    expect(originalDownloadLabel({ type: 'photo', size_bytes: 5, live: { status: 'ready', master_url: '/live.m3u8', duration_ms: 2000 } })).toBe('Download original (photo and Live video)');
  });
});
