import '@testing-library/jest-dom';

import { fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';

import { type Audience } from '@/lib/audience';

import { AudienceField } from './AudienceField';

jest.mock('./UserPicker', () => ({ UserPicker: () => <p>People picker</p> }));

function Harness({ offerOnlyMe, initialIds = [9] }: { offerOnlyMe: boolean; initialIds?: number[] }) {
  const [audience, setAudience] = useState<Audience>('everyone');
  const [ids, setIds] = useState<number[]>(initialIds);
  return <>
    <AudienceField audience={audience} onAudienceChange={setAudience} selectedUserIds={ids} onSelectedUserIdsChange={setIds} offerOnlyMe={offerOnlyMe} />
    <output aria-label="Stored">{audience}:{ids.join(',')}</output>
  </>;
}

describe('AudienceField', () => {
  it('keeps the combined specific-people choice unless Only me is offered', () => {
    render(<Harness offerOnlyMe={false} />);
    expect(screen.getByRole('option', { name: 'Only me / specific people' })).toBeInTheDocument();
    expect(screen.queryByRole('option', { name: 'Only me' })).toBeNull();
  });

  it('stores Only me as specific people with nobody picked, and keeps it apart from Specific people', () => {
    render(<Harness offerOnlyMe />);
    const select = screen.getByLabelText('Who can see this?');

    fireEvent.change(select, { target: { value: 'only-me' } });
    expect(select).toHaveValue('only-me');
    expect(screen.getByLabelText('Stored')).toHaveTextContent('specific:');
    expect(screen.queryByText('People picker')).toBeNull();

    fireEvent.change(select, { target: { value: 'specific' } });
    expect(select).toHaveValue('specific');
    expect(screen.getByText('People picker')).toBeInTheDocument();
    expect(screen.getByText('Pick at least one person. Until you do, only you can see it.')).toBeInTheDocument();
  });
});
