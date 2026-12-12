import { fireEvent, render, screen } from '@testing-library/react';
import { createRef } from 'react';

import { ProtectedImage } from '@/components/protected-image';

const signed = 'https://storage.example.test/photo.jpg?signature=first';
const fallback = '/api/media/by-ulid/01EXAMPLE/asset/original';

describe('ProtectedImage expired storage URLs', () => {
  it('encodes URL metacharacters without rewriting existing storage signature escapes', () => {
    const src = 'https://storage.example.test/a<photo>.jpg?signature=ab%2Bcd%3D&name="frame"';
    render(<ProtectedImage src={src} fallbackSrc={fallback} alt="Example photo" />);
    const image = screen.getByRole('img');
    expect(image).toHaveAttribute('src', 'https://storage.example.test/a%3Cphoto%3E.jpg?signature=ab%2Bcd%3D&name=%22frame%22');
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
  });

  it('uses the supplied storage URL first, then requests the authorized app route only once', () => {
    const onError = jest.fn();
    const ref = createRef<HTMLImageElement>();
    const { rerender } = render(<ProtectedImage ref={ref} src={signed} fallbackSrc={fallback} alt="Example photo" onError={onError} loading="lazy" />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    expect(image).toHaveAttribute('src', signed);
    expect(image).toHaveAttribute('loading', 'lazy');
    expect(ref.current).toBe(image);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
    expect(onError).not.toHaveBeenCalled();
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
    expect(onError).toHaveBeenCalledTimes(1);
    rerender(<ProtectedImage ref={ref} src={signed} fallbackSrc={fallback} alt="Example photo" onError={onError} />);
    expect(image).toHaveAttribute('src', fallback);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
    expect(onError).toHaveBeenCalledTimes(2);
  });

  it('tries a newly issued URL on rerender and permits its own single fallback', () => {
    const { rerender } = render(<ProtectedImage src={signed} fallbackSrc={fallback} alt="Example photo" />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
    const renewed = 'https://storage.example.test/photo.jpg?signature=renewed';
    rerender(<ProtectedImage src={renewed} fallbackSrc={fallback} alt="Example photo" />);
    expect(image).toHaveAttribute('src', renewed);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
  });

  it.each(['https://other.example.test/asset', '//other.example.test/asset', 'javascript:alert(1)', '/\\other.example.test/asset'])('refuses a fallback outside the app: %s', (fallbackSrc) => {
    const onError = jest.fn();
    render(<ProtectedImage src={signed} fallbackSrc={fallbackSrc} alt="Example photo" onError={onError} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', signed);
    expect(onError).toHaveBeenCalledTimes(1);
  });

  it('keeps the existing error handler and image protections without a fallback', () => {
    const onError = jest.fn();
    const onContextMenu = jest.fn();
    render(<ProtectedImage src={fallback} alt="Example photo" onError={onError} onContextMenu={onContextMenu} />);
    const image = screen.getByRole('img', { name: 'Example photo' });
    expect(image).toHaveAttribute('draggable', 'false');
    fireEvent.contextMenu(image);
    expect(onContextMenu).toHaveBeenCalledTimes(1);
    fireEvent.error(image);
    expect(image).toHaveAttribute('src', fallback);
    expect(onError).toHaveBeenCalledTimes(1);
  });
});
