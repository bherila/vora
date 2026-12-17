import { act, fireEvent, render, screen } from '@testing-library/react';

import { UploadTileList } from '@/media/UploadTileList';

afterEach(() => { jest.restoreAllMocks(); });

it('windows large batches while preserving focus, expanded reasons, the full height and the final tile', () => {
  let top = 0;
  jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(636);
  jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top } as DOMRect));
  const original = window.getComputedStyle;
  jest.spyOn(window, 'getComputedStyle').mockImplementation((element) => element.tagName === 'UL'
    ? { paddingTop: '0px', paddingLeft: '0px', paddingRight: '0px', columnGap: '4px' } as CSSStyleDeclaration
    : original(element));
  const { container } = render(<UploadTileList compact={false} count={1000} expanded={10}>
    {(i) => <li key={i} aria-posinset={i + 1}><button type="button">{i}</button></li>}
  </UploadTileList>);
  const list = container.querySelector('ul')!;
  expect(list.style.gridTemplateRows).toBe('repeat(200, 124px)');
  expect(list.children.length).toBeLessThan(60);
  expect(screen.queryByText('501')).toBeNull();
  const focused = screen.getByText('3');
  act(() => focused.focus());
  top = -12800;
  fireEvent.scroll(window);
  expect(screen.getByText('501')).toBeInTheDocument();
  expect(screen.queryByText('15')).toBeNull();
  expect(screen.getByText('10')).toBeInTheDocument();
  expect(focused).toHaveFocus();
  expect(screen.getByText('4')).toBeInTheDocument();
  expect(list.children.length).toBeLessThan(70);
  top = -24900;
  fireEvent.scroll(window);
  expect(screen.getByText('998')).toBeInTheDocument();
  expect(screen.getByText('999')).toBeInTheDocument();
  expect(list.style.gridTemplateRows).toBe('repeat(200, 124px)');
  top = 0;
  fireEvent.scroll(window);
  expect(screen.getByText('15')).toBeInTheDocument();
});
