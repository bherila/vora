import { fireEvent, render, screen, within } from '@testing-library/react';

import { ReportActions } from './ReportActions';

const media = { type: 'media', deleted: false };
const owner = { display_name: 'Riley' };

describe('ReportActions', () => {
  it('dismisses without asking and sends the note for the record', () => {
    const act = jest.fn();
    render(<ReportActions item={media} owner={owner} busy={false} onAct={act} />);
    fireEvent.change(screen.getByLabelText('Note for the record (optional)'), { target: { value: '  Looks fine  ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }));
    expect(act).toHaveBeenCalledWith({ action: 'dismiss', notes: 'Looks fine', reason_for_person: null });
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
  });

  it('lists what a suspension does and keeps the note apart from the reason the person sees', () => {
    const act = jest.fn();
    render(<ReportActions item={media} owner={owner} busy={false} onAct={act} />);
    fireEvent.change(screen.getByLabelText('Note for the record (optional)'), { target: { value: 'Third report' } });
    fireEvent.click(screen.getByRole('button', { name: 'Remove content and suspend…' }));

    const dialog = screen.getByRole('alertdialog');
    expect(within(dialog).getByText('Remove content and suspend Riley?')).toBeInTheDocument();
    expect(within(dialog).getByText('The reported item is removed.')).toBeInTheDocument();
    expect(within(dialog).getByText("Riley's account is suspended, and everything they posted is hidden.")).toBeInTheDocument();
    expect(act).not.toHaveBeenCalled();

    fireEvent.change(within(dialog).getByLabelText('Reason shown to Riley (optional)'), { target: { value: 'Harassment' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Suspend' }));
    expect(act).toHaveBeenCalledWith({ action: 'suspend_owner', notes: 'Third report', reason_for_person: 'Harassment' });
  });

  it('says a legal hold does not suspend, and asks for no reason for the person', () => {
    const act = jest.fn();
    render(<ReportActions item={media} owner={owner} busy={false} onAct={act} />);
    fireEvent.click(screen.getByRole('button', { name: 'Remove content and place legal hold…' }));

    const dialog = screen.getByRole('alertdialog');
    expect(within(dialog).getByText('Their account is not suspended, and their other content stays up.')).toBeInTheDocument();
    expect(within(dialog).queryByLabelText(/Reason shown to/)).not.toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Place legal hold' }));
    expect(act).toHaveBeenCalledWith({ action: 'legal_hold_owner', notes: null, reason_for_person: null });
  });

  it('cancelling a removal does nothing', () => {
    const act = jest.fn();
    render(<ReportActions item={media} owner={owner} busy={false} onAct={act} />);
    fireEvent.click(screen.getByRole('button', { name: 'Remove content' }));
    fireEvent.click(within(screen.getByRole('alertdialog', { name: 'Remove this content?' })).getByRole('button', { name: 'Cancel' }));
    expect(act).not.toHaveBeenCalled();
  });

  it('a reported profile has no content to remove', () => {
    render(<ReportActions item={{ type: 'user', deleted: false }} owner={owner} busy={false} onAct={jest.fn()} />);
    expect(screen.getByRole('button', { name: 'Remove content' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Remove content and suspend…' }));
    expect(within(screen.getByRole('alertdialog')).queryByText('The reported item is removed.')).not.toBeInTheDocument();
  });

  it('account actions need an owner', () => {
    render(<ReportActions item={media} owner={null} busy={false} onAct={jest.fn()} />);
    expect(screen.getByRole('button', { name: 'Remove content and suspend…' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Remove content and place legal hold…' })).toBeDisabled();
  });
});
