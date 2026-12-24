import { ADMIN_EVENT_LABELS, adminDetailLines } from './admin-activity';

describe('adminDetailLines', () => {
  it('says which sanctions were kept after an appeal', () => {
    expect(ADMIN_EVENT_LABELS.admin_appeal_upheld).toBe('Appeal reviewed, sanction kept');
    expect(adminDetailLines('admin_appeal_upheld', { suspended: true, capabilities: ['media.view', 7], note_added: false })).toEqual([
      { label: 'Kept', value: 'Suspension, Restriction: media.view' },
      { label: 'Note added', value: 'No' },
    ]);
  });

  it('describes invites given to everyone', () => {
    expect(ADMIN_EVENT_LABELS.admin_invites_issued_to_all).toBe('Invites given to everyone');
    expect(adminDetailLines('admin_invites_issued_to_all', { quantity: 2, recipients: 33, expires_in_days: null, at_provider: true })).toEqual([
      { label: 'Invites each', value: '2' },
      { label: 'People', value: '33' },
      { label: 'Expire', value: 'Never' },
      { label: 'At the identity provider', value: 'Yes' },
    ]);
  });

  it('lists the default pages added, showing only slugs', () => {
    expect(ADMIN_EVENT_LABELS.admin_default_pages_added).toBe('Default pages added');
    expect(adminDetailLines('admin_default_pages_added', { slugs: ['home', 'terms', '<b>x</b>', 7] })).toEqual([
      { label: 'Pages', value: '/home, /terms' },
    ]);
    expect(adminDetailLines('admin_default_pages_added', { slugs: 'home' })).toEqual([]);
  });
});
