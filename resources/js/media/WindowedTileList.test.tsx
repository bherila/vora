import { act, fireEvent, render, screen } from '@testing-library/react';

import { WindowedTileList } from '@/media/WindowedTileList';

afterEach(() => { jest.restoreAllMocks(); });

it('windows large batches while preserving focus, expanded reasons, the full height and the final tile', () => {
  let top = 0;
  jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(636);
  jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top } as DOMRect));
  const original = window.getComputedStyle;
  jest.spyOn(window, 'getComputedStyle').mockImplementation((element) => element.tagName === 'UL'
    ? { paddingTop: '0px', paddingLeft: '0px', paddingRight: '0px', columnGap: '4px' } as CSSStyleDeclaration
    : original(element));
  const { container } = render(<WindowedTileList layout="upload" itemKey={(index) => index} count={1000} expanded={10}>
    {(i) => <button type="button">{i}</button>}
  </WindowedTileList>);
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

it('reads gallery columns after a resize and keeps the next selectable tile across gaps', () => {
  let columns = '3';
  let top = 0;
  jest.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(596);
  jest.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top } as DOMRect));
  const original = window.getComputedStyle;
  jest.spyOn(window, 'getComputedStyle').mockImplementation((element) => element.tagName === 'UL'
    ? {
      paddingTop: '0px', paddingLeft: '0px', paddingRight: '0px', columnGap: '4px',
      getPropertyValue: (name: string) => name === '--columns' ? columns : '',
    } as CSSStyleDeclaration
    : original(element));
  const selectable = (i: number): boolean => i % 2 === 0;
  const { container } = render(<WindowedTileList layout="gallery" count={300} itemKey={(index) => index} canFocus={selectable}>
    {(i) => selectable(i) ? <button type="button">{i}</button> : null}
  </WindowedTileList>);
  const list = container.querySelector('ul')!;
  expect(list.style.gridTemplateRows).toBe('repeat(100, 196px)');
  const focused = screen.getByText('4');
  act(() => focused.focus());
  columns = '6';
  top = -3000;
  fireEvent.resize(window);
  expect(list.style.gridTemplateRows).toBe('repeat(50, 96px)');
  expect(focused).toHaveFocus();
  const next = screen.getByText('6');
  fireEvent.blur(focused, { relatedTarget: next });
  expect(next).toBeInTheDocument();
  act(() => next.focus());
  expect(next).toHaveFocus();
  expect(screen.queryByText('10')).toBeNull();
  expect(screen.getByText('180').closest('li')).toHaveAttribute('aria-posinset', '181');
  expect(screen.getByText('298').closest('li')).toHaveAttribute('aria-setsize', '300');
});
