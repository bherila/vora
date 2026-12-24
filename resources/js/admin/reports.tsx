import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AccountFilterNotice, type FilteredAccount } from '@/admin/AccountFilterNotice';
import { AdminPage } from '@/admin/AdminPage';
import { statusLabel } from '@/admin/status-labels';
import { accountHref, readUrlAccount, readUrlFilter, writeUrlFilter } from '@/admin/url-filters';
import { PrivatePlayer } from '@/chat/PrivatePlayer';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

import { type ReportActionInput, ReportActions } from './ReportActions';

type StatusFilter = 'open' | 'resolved' | 'dismissed' | 'all';

const FILTERS: StatusFilter[] = ['open', 'resolved', 'dismissed', 'all'];

interface ReportOwner {
  id: number;
  display_name: string;
  email: string | null;
  is_banned: boolean;
  is_on_legal_hold: boolean;
}

interface Reportable {
  type: 'media' | 'story' | 'post' | 'character' | 'user' | 'chat_message' | 'video_moment';
  id: number | string;
  label: string;
  href: string | null;
  deleted: boolean;
  owner: ReportOwner | null;
}

interface ChatEvidence {
  body: string;
  sent_at: string | null;
  conversation_id: string;
  message_id: string;
  has_photo?: boolean;
  video?: boolean;
  sender: { id: string; display_name: string };
}

interface MomentEvidence {
  moment_id: string;
  caption: string | null;
  time_ms: number;
  saved_at: string | null;
  media_id: string;
  media_title: string | null;
  author: { display_name: string | null };
}

function isChatEvidence(evidence: AdminReport['evidence']): evidence is ChatEvidence {
  return evidence !== null && 'body' in evidence;
}

function isMomentEvidence(evidence: AdminReport['evidence']): evidence is MomentEvidence {
  return evidence !== null && 'moment_id' in evidence;
}

function formatMomentTime(ms: number): string {
  const total = Math.floor(ms / 1000);
  const hours = Math.floor(total / 3600);
  const minutes = Math.floor((total % 3600) / 60);
  const seconds = String(total % 60).padStart(2, '0');
  return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}` : `${minutes}:${seconds}`;
}

/** What was reported, by the name AdminReportController::TYPES gives it. */
const REPORTED_TYPES: Record<string, string> = {
  user: t('User'),
  character: t('Persona'),
  media: t('Media'),
  story: t('Story'),
  post: t('Feed post'),
  chat_message: t('Private message'),
  video_moment: t('Saved moment'),
};

interface AdminReport {
  id: number;
  reason: string;
  reason_label: string;
  details: string | null;
  status: 'open' | 'resolved' | 'dismissed';
  resolution: string | null;
  created_at: string | null;
  reviewed_at: string | null;
  reporter: { id: number; display_name: string; email: string | null } | null;
  reviewer: { id: number; display_name: string } | null;
  reportable: Reportable | null;
  evidence: ChatEvidence | MomentEvidence | null;
  /** A short-lived link to a reported moment's server frame, when it exists. */
  moment_frame_url?: string | null;
  adjacent_context: Array<{
    message_id: string;
    body: string;
    sent_at: string | null;
    sender: { id: string; display_name: string };
    reported: boolean;
  }>;
}

interface PagedReports {
  data: AdminReport[];
  meta?: { has_more: boolean };
  filtered_user?: FilteredAccount | null;
  filtered_reporter?: FilteredAccount | null;
}

const APPLIED: Record<ReportActionInput['action'], string> = {
  dismiss: t('Report dismissed.'),
  delete_item: t('Content removed.'),
  suspend_owner: t('Content removed and account suspended.'),
  legal_hold_owner: t('Content removed and account placed on legal hold.'),
};

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : t('Request failed.');
}

function formatDate(value: string | null): string {
  return value ? new Date(value).toLocaleString(formatLocale()) : '';
}

function statusClass(status: AdminReport['status']): string {
  switch (status) {
    case 'resolved':
      return 'text-green-700';
    case 'dismissed':
      return 'text-muted-foreground';
    default:
      return 'text-amber-700 dark:text-amber-400';
  }
}

export function AdminReportsPage() {
  const [items, setItems] = useState<AdminReport[]>([]);
  const [filter, setFilter] = useState<StatusFilter>(() => readUrlFilter('status', FILTERS, 'open'));
  // Links from the Users page narrow the list to one account.
  const [aboutId, setAboutId] = useState(() => readUrlAccount('user_id'));
  const [reporterId, setReporterId] = useState(() => readUrlAccount('reporter_id'));
  const [about, setAbout] = useState<FilteredAccount | null>(null);
  const [reporter, setReporter] = useState<FilteredAccount | null>(null);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [busy, setBusy] = useState<Record<number, boolean>>({});

  const latest = useRef(0);
  const load = useCallback(async (next: StatusFilter, nextPage = 1): Promise<void> => {
    // Ignore a list that arrives after another filter was chosen.
    const request = ++latest.current;
    if (nextPage > 1) {
      setLoadingMore(true);
    } else {
      setLoading(true);
    }
    try {
      const params = new URLSearchParams({ page: String(nextPage) });
      if (next !== 'all') {
        params.set('status', next);
      }
      if (aboutId !== null) params.set('user_id', String(aboutId));
      if (reporterId !== null) params.set('reporter_id', String(reporterId));
      const response = (await fetchWrapper.get(`/api/admin/reports?${params.toString()}`)) as PagedReports;
      if (request !== latest.current) return;
      const rows = response.data ?? [];
      setItems((current) => (nextPage > 1 ? [...current, ...rows] : rows));
      setHasMore(response.meta?.has_more ?? false);
      setPage(nextPage);
      setAbout(response.filtered_user ?? null);
      setReporter(response.filtered_reporter ?? null);
    } catch (err) {
      if (request === latest.current) toast.error(getErrorMessage(err));
    } finally {
      if (request === latest.current) {
        setLoading(false);
        setLoadingMore(false);
      }
    }
  }, [aboutId, reporterId]);

  const chooseFilter = (value: StatusFilter): void => {
    writeUrlFilter('status', value, 'open');
    setFilter(value);
  };

  useEffect(() => {
    void load(filter, 1);
  }, [filter, load]);

  const act = async (report: AdminReport, input: ReportActionInput): Promise<void> => {
    setBusy((current) => ({ ...current, [report.id]: true }));
    try {
      const response = (await fetchWrapper.post(`/api/admin/reports/${report.id}/act`, {
        ...input,
      })) as { data: AdminReport };
      // Drop the row from the open queue, or replace it in place otherwise.
      setItems((current) => (filter === 'open'
        ? current.filter((r) => r.id !== report.id)
        : current.map((r) => (r.id === report.id ? response.data : r))));
      toast.success(APPLIED[input.action]);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy((current) => ({ ...current, [report.id]: false }));
    }
  };

  return (
    <AdminPage title={t('Abuse reports')} description={t('Review reported media, stories, and posts, and act on the item or the account.')}>
      <div className="flex flex-wrap gap-2">
        {FILTERS.map((value) => (
          <Button key={value} type="button" size="sm" aria-pressed={filter === value} variant={filter === value ? 'default' : 'outline'} onClick={() => chooseFilter(value)}>
            {statusLabel(value)}
          </Button>
        ))}
      </div>
      {aboutId !== null && (
        <AccountFilterNotice label={t('Reports about')} id={aboutId} account={about} onClear={() => { writeUrlFilter('user_id', '', ''); setAboutId(null); }} />
      )}
      {reporterId !== null && (
        <AccountFilterNotice label={t('Reports sent by')} id={reporterId} account={reporter} onClear={() => { writeUrlFilter('reporter_id', '', ''); setReporterId(null); }} />
      )}

      {loading ? (
        <p className="text-muted-foreground">{t('Loading…')}</p>
      ) : items.length === 0 ? (
        <p className="text-muted-foreground">{t('No reports in this view.')}</p>
      ) : (
        <div className="space-y-4">
          {items.map((report) => {
            const item = report.reportable;
            const owner = item?.owner ?? null;
            const isBusy = busy[report.id] ?? false;
            return (
              <Card key={report.id}>
                <CardHeader>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <CardTitle className="text-base">{report.reason_label}</CardTitle>
                    <span className={`text-sm font-medium ${statusClass(report.status)}`}>{statusLabel(report.status)}</span>
                  </div>
                </CardHeader>
                <CardContent className="space-y-3 text-sm">
                  <div className="flex flex-wrap items-center gap-2">
                    {item ? (
                      <>
                        <Badge variant="outline">{REPORTED_TYPES[item.type] ?? item.type}</Badge>
                        {item.href ? (
                          <a className="underline underline-offset-4" href={item.href} target="_blank" rel="noreferrer">{item.label}</a>
                        ) : (
                          <span className="font-medium">{item.label}</span>
                        )}
                        {item.deleted && <Badge variant="outline" className="text-destructive">{t('removed')}</Badge>}
                      </>
                    ) : (
                      <span className="text-muted-foreground">{t('The reported item no longer exists.')}</span>
                    )}
                  </div>

                  {owner && (
                    <p className="text-muted-foreground">
                      {tx('Owner: :value', { value: <a className="font-medium text-foreground underline underline-offset-4" href={accountHref(owner.id)}>{owner.display_name}</a> })}{owner.email && <> ({owner.email})</>}
                      {owner.is_banned && <Badge variant="outline" className="ml-2 text-destructive">{t('suspended')}</Badge>}
                      {owner.is_on_legal_hold && <Badge variant="outline" className="ml-2 text-amber-700 dark:text-amber-400">{t('legal hold')}</Badge>}
                    </p>
                  )}

                  {report.details && <p className="rounded-md bg-muted px-3 py-2">{report.details}</p>}

                  {isMomentEvidence(report.evidence) && (
                    <section className="space-y-2 rounded-md border border-border p-3" aria-label={t('Reported moment evidence')}>
                      <p className="font-medium">
                        {t('Moment at :time_ms in :media_title, saved by :name', { time_ms: formatMomentTime(report.evidence.time_ms), media_title: report.evidence.media_title ?? t('a video'), name: report.evidence.author.display_name ?? t('someone') })}
                      </p>
                      {report.moment_frame_url ? (
                        <img src={report.moment_frame_url} alt={t('Reported frame')} className="max-h-64 rounded-md bg-muted object-contain" />
                      ) : (
                        <p className="text-xs text-muted-foreground">{t('The frame is not available.')}</p>
                      )}
                      {report.evidence.caption !== null && <p className="whitespace-pre-wrap break-words">{report.evidence.caption}</p>}
                      <p className="text-xs text-muted-foreground">{t('Saved :saved_at', { saved_at: formatDate(report.evidence.saved_at) })}</p>
                    </section>
                  )}

                  {isChatEvidence(report.evidence) && (
                    <section className="space-y-2 rounded-md border border-border p-3" aria-label={t('Reported message evidence')}>
                      <p className="font-medium">{t('Reported message from :name', { name: report.evidence.sender.display_name })}</p>
                      <p className="whitespace-pre-wrap break-words">{report.evidence.body}</p>
                      <p className="text-xs text-muted-foreground">{t('Sent :sent_at', { sent_at: formatDate(report.evidence.sent_at) })}</p>
                      {report.evidence.video ? <PrivatePlayer src={'/api/admin/reports/' + report.id + '/play/master.m3u8'} /> : report.evidence.has_photo && <a className="underline" href={'/api/admin/reports/' + report.id + '/photo'} target="_blank" rel="noreferrer">{t('View reported photo')}</a>}
                      {report.adjacent_context.length > 1 && (
                        <details>
                          <summary className="cursor-pointer text-xs text-muted-foreground">{t('Show bounded adjacent context')}</summary>
                          <ol className="mt-2 space-y-2 border-l border-border pl-3">
                            {report.adjacent_context.map((message) => (
                              <li key={message.message_id} className={message.reported ? 'font-medium' : ''}>
                                <span className="text-xs text-muted-foreground">{message.sender.display_name} · {formatDate(message.sent_at)}</span>
                                <p className="whitespace-pre-wrap break-words">{message.body}</p>
                              </li>
                            ))}
                          </ol>
                        </details>
                      )}
                    </section>
                  )}

                  <p className="text-xs text-muted-foreground">
                    {t('Reported by')}{' '}{report.reporter ? <a className="underline underline-offset-4" href={accountHref(report.reporter.id)}>{report.reporter.display_name}</a> : t('unknown')} · {formatDate(report.created_at)}
                  </p>

                  {report.status !== 'open' ? (
                    <p className="text-xs text-muted-foreground">
                      {report.resolution} {report.reviewer && <>· {t('reviewed by :name', { name: report.reviewer.display_name })}</>} {report.reviewed_at && <>· {formatDate(report.reviewed_at)}</>}
                    </p>
                  ) : (
                    <ReportActions item={item} owner={owner} busy={isBusy} onAct={(input) => void act(report, input)} />
                  )}
                </CardContent>
              </Card>
            );
          })}
        </div>
      )}

      {hasMore && (
        <div className="mt-6 flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(filter, page + 1)}>
            {loadingMore ? t('Loading…') : t('Load more')}
          </Button>
        </div>
      )}

      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-reports');
if (mountEl) {
  createRoot(mountEl).render(<AdminReportsPage />);
}
