import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState, type CSSProperties, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, NavLink, Route, Routes, useLocation, useNavigate } from 'react-router-dom';
import {
  activateInvitation, ApiError, api, currentUser, issueDesktopHandoff, logout, onboardingStatus, pauseCurrentTaskTimerOnTabExit,
  ownDesktopDevices, prepareSignInCsrf, requestFirstLoginOtp, requestPasswordReset, resetPassword, safeDesktopDownloadUrl, safeDesktopLaunchUrl, safeDesktopShutdownUrl, signIn,
  checkLoginRequirements, switchWorkspace, verifyMfa, type AuthenticationResponse, type CurrentUser, type DesktopHandoff,
} from './api';
import { captureLoginLocation, LocationCaptureError, LOGIN_LOCATION_CAPTURE_TIMEOUT_MS, signInWithLocationFallback, formatLocationCaptureError } from './auth';
import { EevLogo } from './BrandLogo';
import { PortalIcon, type PortalIconName } from './charts';
import { initialsFromName } from './format';
const OnboardingWorkflow = lazy(() => import('./OnboardingWorkflow').then((module) => ({ default: module.OnboardingWorkflow })));
const EmployeeWorkspaceDashboard = lazy(() => import('./EmployeeWorkspace').then((module) => ({ default: module.EmployeeWorkspaceDashboard })));
const EmployeeWorkspacePage = lazy(() => import('./EmployeeWorkspacePages').then((module) => ({ default: module.EmployeeWorkspacePage })));
const AiAssistantPage = lazy(() => import('./AiAssistantPage').then((module) => ({ default: module.AiAssistantPage })));
const RoleWorkspaceDashboard = lazy(() => import('./RoleWorkspacePages').then((module) => ({ default: module.RoleWorkspaceDashboard })));
const RoleWorkspacePage = lazy(() => import('./RoleWorkspacePages').then((module) => ({ default: module.RoleWorkspacePage })));
const MonthlyAnalyticsPage = lazy(() => import('./MonthlyAnalyticsPage').then((module) => ({ default: module.MonthlyAnalyticsPage })));
const ProductivityComparisonPage = lazy(() => import('./ProductivityComparisonPage').then((module) => ({ default: module.ProductivityComparisonPage })));
const AdminPolicyManagementPage = lazy(() => import('./AdminPolicyManagementPage').then((module) => ({ default: module.AdminPolicyManagementPage })));
const HolidayCalendarPage = lazy(() => import('./HolidayCalendarPage').then((module) => ({ default: module.HolidayCalendarPage })));
const IdleExceptionsPage = lazy(() => import('./IdleExceptionsPage').then((module) => ({ default: module.IdleExceptionsPage })));
const InitialOrganizationSetup = lazy(() => import('./RoleWorkspacePages').then((module) => ({ default: module.InitialOrganizationSetup })));
import { onboardingDashboardAllowed } from './onboarding';
import { DesktopOnboardingWizard, isDesktopOnboardingSkipped } from './DesktopOnboardingWizard';
import { isDesktopAbandoned, useDesktopConnect, type DesktopConnectStatus } from './desktopConnect';
import { backgrounds, effectiveTheme, glass, isFlatDarkTheme, loadColorMode, loadTheme, saveColorMode, saveTheme, themeCssVariables, type ColorMode, type ThemeChoice } from './theme';
import { ColorModeToggle } from './ColorModeToggle';
import { canSwitchWorkspace, roleFromWorkspace, type Role } from './workspace';
import { clearRememberedDesktopDeviceId, LAST_DESKTOP_DEVICE_ID_KEY, preferredLiveDesktopDeviceId } from './desktopHandoffRecovery';
import {
  clearDesktopBrowserFlags, clearDesktopFlagsOnUserChange, clearWasSignedIn,
  hasDesktopInstallerBeenRequested, isDesktopPairedOnThisBrowser,
  rememberDesktopInstallerRequested, rememberDesktopPairedOnThisBrowser, wasSignedIn,
} from './desktopBrowserState';
import {
  autoReconnectKey, decideAutoReconnect, presenceRowForReadiness,
  rememberedDesktopDeviceId, useDesktopReadiness,
} from './desktopReadiness';
import { ErrorBoundary } from './ErrorBoundary';
import type { SessionExpiredDetail } from './api';

type NavItem = { label: string; path: string; icon: PortalIconName; endpoint?: string; group?: string };

// Yash explicitly decided on 2026-12-14 to publish the (unsigned) installer
// v8 for all employees: it is hosted on his Google Drive, anyone-with-link,
// so employees arriving on the portal get the download automatically and he
// has one link to send everyone. SmartScreen guidance ("More info" -> "Run
// anyway") stays in the onboarding wizard. VITE_EEV_DESKTOP_DOWNLOAD_URL
// overrides this default when configured; validation applies either way.
const DEFAULT_DESKTOP_DOWNLOAD_URL = 'https://drive.google.com/uc?id=1MAPsB3UDyd8gfKDw4U0vb5kwMwux_RhF&export=download';
const desktopDownloadUrl = safeDesktopDownloadUrl(import.meta.env.VITE_EEV_DESKTOP_DOWNLOAD_URL || DEFAULT_DESKTOP_DOWNLOAD_URL);

function getLastDesktopDeviceId(): number | undefined {
  try {
    const raw = window.localStorage.getItem(LAST_DESKTOP_DEVICE_ID_KEY);
    const parsed = raw ? Number(raw) : NaN;
    return Number.isInteger(parsed) && parsed > 0 ? parsed : undefined;
  } catch {
    return undefined;
  }
}

function rememberLastDesktopDeviceId(deviceId?: number | null): void {
  if (typeof deviceId !== 'number' || !Number.isInteger(deviceId) || deviceId <= 0) return;
  try { window.localStorage.setItem(LAST_DESKTOP_DEVICE_ID_KEY, String(deviceId)); }
  catch { /* Handoff still succeeds when browser storage is unavailable. */ }
}

function requestFirstDesktopInstallerDownload(userId?: number | null): void {
  if (!desktopDownloadUrl || isDesktopPairedOnThisBrowser(userId) || hasDesktopInstallerBeenRequested(userId)) return;
  rememberDesktopInstallerRequested(userId);
  const link = document.createElement('a');
  link.href = desktopDownloadUrl;
  link.download = 'EEV-Workforce-Setup.exe';
  link.rel = 'noopener';
  link.style.display = 'none';
  document.body.appendChild(link);
  link.click();
  link.remove();
}

function DesktopInstallerFallback({ description = 'Download EEV Workforce Desktop for secure, server-authorized System Work.', userId, desktopConnected }: { description?: string; userId?: number | null; desktopConnected?: boolean }) {
  // The download path reappears whenever the desktop is not connected —
  // a stale paired flag must never hide it (Dec 2026 audit). It only
  // hides for a verified-connected desktop, or (before readiness is
  // known) a browser already paired for this user.
  if (!desktopDownloadUrl || desktopConnected) return null;
  if (desktopConnected === undefined && isDesktopPairedOnThisBrowser(userId)) return null;
  return <section className="desktop-handoff" aria-label="EEV Desktop installer">
    <div><strong>EEV Workforce Desktop</strong><p>{description}</p></div>
    <a className="desktop-launch" href={desktopDownloadUrl} onClick={() => rememberDesktopInstallerRequested(userId)}>Download for Windows</a>
  </section>;
}

/** MFA grace-mode nag: visible enrol prompt, never blocks the login. */
export function MfaEnrolNag({ enrolUrl }: { enrolUrl?: string }) {
  const href = enrolUrl && enrolUrl.startsWith('/') && !enrolUrl.startsWith('//') ? enrolUrl : '/security';
  return <section className="desktop-handoff" aria-label="MFA enrolment required" role="alert">
    <div>
      <strong>Set up multi-factor authentication</strong>
      <p>Your Admin/HR account must use MFA. You are signed in for now, but enrol an authenticator app before enforcement begins.</p>
    </div>
    <Link className="desktop-launch" to={href}>Enrol MFA now</Link>
  </section>;
}

const navigation: Record<Role, NavItem[]> = {
  Employee: [
    { label: 'Dashboard', path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'Attendance', path: '/attendance', icon: 'cal', group: 'Dashboard' },
    { label: 'Projects', path: '/projects', icon: 'layers', group: 'Dashboard' },
    { label: 'Tasks', path: '/tasks', icon: 'task', group: 'Dashboard' },
    { label: 'Meetings', path: '/meetings', icon: 'vid', group: 'Work & Time' },
    { label: 'Leave', path: '/leave', icon: 'plane', group: 'Work & Time' },
    { label: 'WFH', path: '/wfh', icon: 'home', group: 'Work & Time' },
    { label: 'Overtime', path: '/overtime', icon: 'clock', group: 'Work & Time' },
    { label: 'Idle Exceptions', path: '/idle-exceptions', icon: 'clock', group: 'Work & Time' },
    { label: 'On Duty', path: '/on-duty', icon: 'brief', group: 'Work & Time' },
    { label: 'Work Summary', path: '/work-summary', icon: 'bars', group: 'Reporting' },
    { label: 'TCR', path: '/tcr', icon: 'doc', group: 'Reporting' },
    { label: 'Calendar', path: '/leave-calendar', icon: 'calok', group: 'Reporting' },
    { label: 'Monthly Analytics', path: '/monthly-analytics', icon: 'bars', group: 'Reporting' },
    { label: 'Notifications', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Policies & Notices', path: '/policies', icon: 'book', group: 'Workspace' },
    { label: 'Assets', path: '/assets', icon: 'box', group: 'Workspace' },
    { label: 'Salary', path: '/salary', icon: 'coins', group: 'Workspace' },
    { label: 'Profile', path: '/profile', icon: 'usr', group: 'Account' },
    { label: 'Security', path: '/security', icon: 'lock', group: 'Account' },
    { label: 'Sessions & devices', path: '/sessions', icon: 'shield', group: 'Account' },
    { label: 'AI Assistant', path: '/assistant', icon: 'sparkle', group: 'Account' },
  ],
  'Team Leader': [
    { label: 'Dashboard', path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'My Team', path: '/team', icon: 'users', group: 'Dashboard' },
    { label: 'Assignments', path: '/assignments', icon: 'layers', group: 'Dashboard' },
    { label: 'Attendance', path: '/attendance', icon: 'cal', group: 'Operations' },
    { label: 'Tasks', path: '/tasks', icon: 'task', group: 'Operations' },
    { label: 'Work Summaries', path: '/work-summary', icon: 'bars', group: 'Operations' },
    { label: 'TCR Review', path: '/tcr', icon: 'doc', group: 'Operations' },
    { label: 'Approvals', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Reviews' },
    { label: 'Idle Exceptions', path: '/idle-exceptions', icon: 'clock', group: 'Reviews' },
    { label: 'Meetings', path: '/meetings', icon: 'vid', group: 'Reviews' },
    { label: 'Performance', path: '/performance', icon: 'trend', group: 'Reviews' },
    { label: 'Monthly Analytics', path: '/monthly-analytics', icon: 'bars', group: 'Reviews' },
    { label: 'Team Comparison', path: '/team-comparison', icon: 'bars', group: 'Reviews' },
    { label: 'Notifications', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Sessions & devices', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  Manager: [
    { label: 'Dashboard', path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'My Team', path: '/team', icon: 'users', group: 'Dashboard' },
    { label: 'Projects', path: '/projects', icon: 'layers', group: 'Dashboard' },
    { label: 'Tasks', path: '/tasks', icon: 'task', group: 'Operations' },
    { label: 'Attendance', path: '/attendance', icon: 'cal', group: 'Operations' },
    { label: 'Work Summaries', path: '/work-summary', icon: 'bars', group: 'Operations' },
    { label: 'TCR Review', path: '/tcr', icon: 'doc', group: 'Operations' },
    { label: 'Finance', path: '/finance', icon: 'coins', group: 'Management' },
    { label: 'Approvals', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Management' },
    { label: 'Leave', path: '/leave', icon: 'umbrella', group: 'Management' },
    { label: 'WFH', path: '/wfh', icon: 'home', group: 'Requests' },
    { label: 'Overtime', path: '/overtime', icon: 'clock', group: 'Requests' },
    { label: 'On Duty', path: '/on-duty', icon: 'brief', group: 'Requests' },
    { label: 'Meetings', path: '/meetings', icon: 'vid', group: 'Insights' },
    { label: 'Performance', path: '/performance', icon: 'trophy', group: 'Insights' },
    { label: 'Monthly Analytics', path: '/monthly-analytics', icon: 'bars', group: 'Insights' },
    { label: 'Team Comparison', path: '/team-comparison', icon: 'bars', group: 'Insights' },
    { label: 'Notifications', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Sessions & devices', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  HR: [
    { label: 'Dashboard', path: '/', icon: 'home', group: 'Overview' },
    { label: 'Employees', path: '/employees', icon: 'users', group: 'People' },
    { label: 'Onboarding', path: '/onboarding', icon: 'uadd', group: 'People' },
    { label: 'Directory', path: '/directory', icon: 'book', group: 'People' },
    { label: 'Attendance & TCR', path: '/attendance', icon: 'cal', group: 'Operations' },
    { label: 'Attendance Reconciliation', path: '/attendance-reconciliation', icon: 'calok', group: 'Operations' },
    { label: 'Leave Management', path: '/leave', icon: 'calok', group: 'Operations' },
    { label: 'Performance', path: '/performance', icon: 'bars', group: 'Operations' },
    { label: 'Salary & Incentives', path: '/salary', icon: 'coins', group: 'Operations' },
    { label: 'Assets', path: '/assets', icon: 'box', group: 'Operations' },
    { label: 'Employee Exit', path: '/exit', icon: 'exit', group: 'Lifecycle' },
    { label: 'Bulk Import', path: '/import', icon: 'cloud', group: 'Lifecycle' },
    { label: 'Policies', path: '/policies', icon: 'doc', group: 'Governance' },
    { label: 'Notices', path: '/notices', icon: 'mega', group: 'Governance' },
    { label: 'Reports', path: '/reports', icon: 'trend', group: 'Governance' },
    { label: 'Monthly Analytics', path: '/monthly-analytics', icon: 'bars', group: 'Governance' },
    { label: 'Team Comparison', path: '/team-comparison', icon: 'bars', group: 'Governance' },
    { label: 'Location exemptions', path: '/location-exemptions', icon: 'lock', group: 'Governance' },
    { label: 'Holiday Calendar', path: '/holiday-calendar', icon: 'doc', group: 'Governance' },
    { label: 'Shifts', path: '/shifts', icon: 'clock', group: 'Governance' },
    { label: 'Notifications', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Profile', path: '/profile', icon: 'usr', group: 'Workspace' },
    { label: 'Security', path: '/security', icon: 'lock', group: 'Workspace' },
    { label: 'Sessions & devices', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  Admin: [
    { label: 'Dashboard', path: '/', icon: 'home', group: 'Overview' },
    { label: 'Employees', path: '/employees', icon: 'users', group: 'Directory' },
    { label: 'Onboarding review', path: '/onboarding', icon: 'uadd', group: 'Directory' },
    { label: 'Organization', path: '/organization', icon: 'layers', group: 'Directory' },
    { label: 'Projects', path: '/projects', icon: 'layers', group: 'Operations' },
    { label: 'Tasks', path: '/tasks', icon: 'task', group: 'Operations' },
    { label: 'Attendance', path: '/attendance', icon: 'cal', endpoint: '/api/v1/attendance/admin/records', group: 'Operations' },
    { label: 'Idle Exceptions', path: '/idle-exceptions', icon: 'clock', group: 'Operations' },
    { label: 'Finance', path: '/finance', icon: 'coins', group: 'Operations' },
    { label: 'Approvals', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Operations' },
    { label: 'Leave Management', path: '/leave', icon: 'calok', group: 'Operations' },
    { label: 'Performance', path: '/performance', icon: 'trend', group: 'Operations' },
    { label: 'Assets', path: '/assets', icon: 'box', group: 'Operations' },
    { label: 'Offices', path: '/offices', icon: 'building', group: 'Infrastructure' },
    { label: 'Devices', path: '/devices', icon: 'mon', group: 'Infrastructure' },
    { label: 'Shifts', path: '/shifts', icon: 'clock', group: 'Infrastructure' },
    { label: 'Attendance Reconciliation', path: '/attendance-reconciliation', icon: 'calok', group: 'Infrastructure' },
    { label: 'Permissions', path: '/permissions', icon: 'shield', group: 'Governance' },
    { label: 'Policies & Video', path: '/policies', icon: 'vid', group: 'Governance' },
    { label: 'Policy Management', path: '/policy-settings', icon: 'doc', group: 'Governance' },
    { label: 'Holiday Calendar', path: '/holiday-calendar', icon: 'doc', group: 'Governance' },
    { label: 'Reports', path: '/reports', icon: 'bars', group: 'Insights' },
    { label: 'Monthly Analytics', path: '/monthly-analytics', icon: 'bars', group: 'Insights' },
    { label: 'Team Comparison', path: '/team-comparison', icon: 'bars', group: 'Insights' },
    { label: 'Automation', path: '/automations', icon: 'bolt', group: 'System' },
    { label: 'Settings', path: '/settings', icon: 'gear', group: 'System' },
    { label: 'Location exemptions', path: '/location-exemptions', icon: 'lock', group: 'System' },
    { label: 'Bulk Import', path: '/import', icon: 'cloud', group: 'System' },
    { label: 'Profile', path: '/profile', icon: 'usr', group: 'System' },
    { label: 'Security', path: '/security', icon: 'lock', group: 'System' },
    { label: 'Notifications', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'System' },
    { label: 'Sessions & devices', path: '/sessions', icon: 'shield', group: 'System' },
    { label: 'AI Assistant', path: '/assistant', icon: 'sparkle', group: 'System' },
  ],
};

function themeStyles(theme: ThemeChoice): CSSProperties {
  return themeCssVariables(theme) as CSSProperties;
}

function Card({ title, children }: { title: string; children: ReactNode }) {
  return <section className="glass-card"><h2>{title}</h2>{children}</section>;
}

function Empty({ label }: { label: string }) {
  return <div className="empty-state"><span aria-hidden="true">◌</span><p>{label}</p></div>;
}

function Dashboard({ user, role, unread }: { user: CurrentUser; role: Role; unread?: number }) {
  if (role === 'Employee') return <EmployeeWorkspaceDashboard
    name={user.name}
    unread={unread}
    officeId={user.employee?.office_id ?? null}
    userId={user.id}
    workspaceId={user.active_workspace?.id ?? null}
  />;
  return <RoleWorkspaceDashboard role={role} name={user.name.split(' ')[0]} unread={unread} />;
}

function ResourcePage({ item, role, user }: { item: NavItem; role: Role; user: CurrentUser }) {
  if (item.path === '/assistant') return <AiAssistantPage />;
  if (item.path === '/monthly-analytics') return <MonthlyAnalyticsPage role={role} userId={user.id} />;
  if (item.path === '/team-comparison') return <ProductivityComparisonPage />;
  if (item.path === '/policy-settings') return <AdminPolicyManagementPage />;
  if (item.path === '/holiday-calendar') return <HolidayCalendarPage />;
  if (item.path === '/idle-exceptions') return <IdleExceptionsPage role={role} />;
  if (role === 'Employee' || item.path === '/profile' || item.path === '/security') return <EmployeeWorkspacePage item={item} user={user} />;
  return <RoleWorkspacePage role={role} item={item} />;
}

function AuthPanel({ title, description, children }: { title: string; description: string; children: ReactNode }) {
  return <div className="login-page"><section className="login-panel"><div className="brand-mark brand-logo"><EevLogo /></div><h1>{title}</h1><p>{description}</p>{children}</section></div>;
}

function describeAuthFailure(error: unknown): string {
  if (!(error instanceof ApiError)) return 'Connection failed. Check the server and try again.';
  if (error.code === 'location_required') return 'Location is required for this sign-in. Allow precise location and retry. Approved WFH eligibility is checked by the server.';
  if (error.code === 'location_low_accuracy') return 'Location accuracy is too low. Retry location with Windows Location services and Wi-Fi enabled.';
  if (error.code === 'location_outside_boundary') return 'You appear to be outside the office area. Move inside it and retry.';
  if (error.code === 'shift_not_configured') return 'Your office is not configured. Contact HR before signing in.';
  if (error.code === 'location_invalid') return 'The server could not verify this location. Enable precise location, try within your office, or contact an administrator. WFH eligibility is checked only by the server.';
  if (error.code === 'mfa_challenge_expired' || error.code === 'mfa_challenge_invalid') return 'This MFA challenge expired. Sign in again to receive a new challenge.';
  if (error.status === 419) return 'The secure session expired. Reload the page and try again.';
  if (error.status >= 500) return 'Authentication is temporarily unavailable. Try again later.';
  return error.message;
}

function queryCredential(name: string): string {
  return typeof window === 'undefined' ? '' : new URL(window.location.href).searchParams.get(name) ?? '';
}

function removeCredentialQuery(): void {
  const url = new URL(window.location.href);
  if (url.searchParams.has('token') || url.searchParams.has('email')) {
    window.history.replaceState(window.history.state, '', url.pathname);
  }
}

function Login({ onSuccess, expiredMessage, shutdownUrl }: { onSuccess: (response: AuthenticationResponse) => Promise<void>; expiredMessage?: string; shutdownUrl?: string }) {
  useEffect(() => { prepareSignInCsrf(); }, []);
  const [identity, setIdentity] = useState(''); const [password, setPassword] = useState('');
  const [code, setCode] = useState(''); const [recoveryCode, setRecoveryCode] = useState('');
  const [proofType, setProofType] = useState<'code' | 'recovery_code'>('code');
  const [challenge, setChallenge] = useState<string | null>(null);
  const [error, setError] = useState(''); const [locationNote, setLocationNote] = useState(''); const [working, setWorking] = useState(false);
  const [locationPending, setLocationPending] = useState(false);
  const [locationRetryAvailable, setLocationRetryAvailable] = useState(false);
  async function submit(event: FormEvent) {
    event.preventDefault(); setWorking(true); setError(''); setLocationRetryAvailable(false);
    try {
      if (challenge) {
        const proof = proofType === 'code' ? { code } : { recovery_code: recoveryCode };
        await onSuccess(await verifyMfa(challenge, proof));
      } else {
        setLocationNote('');
        const result = await signInWithLocationFallback(
          identity.trim(), password, signIn,
          async (maxAccuracyMeters) => {
            try {
              const location = await captureLoginLocation(undefined, maxAccuracyMeters);
              setLocationNote(`Office location captured (±${Math.round(location.accuracy_meters)} m). The server is checking the assigned office boundary.`);
              return location;
            } finally {
              setLocationPending(false);
            }
          },
          () => {
            setLocationRetryAvailable(true);
            setLocationPending(true);
            setLocationNote(`This account requires office location verification. Requesting a fresh, high-accuracy location; this can take up to ${Math.ceil(LOGIN_LOCATION_CAPTURE_TIMEOUT_MS / 1000)} seconds. Keep this tab open.`);
          },
          checkLoginRequirements,
        );
        if (result.code === 'mfa_required' && result.challenge_id) {
          setChallenge(result.challenge_id); setPassword(''); setCode(''); setRecoveryCode(''); setLocationNote(''); return;
        }
        await onSuccess(result);
      }
    } catch (failure) {
      if (failure instanceof LocationCaptureError) {
        setLocationPending(false);
        setLocationRetryAvailable(true);
        setLocationNote(formatLocationCaptureError(failure));
      } else {
        setError(describeAuthFailure(failure));
        if (failure instanceof ApiError && ['location_required', 'location_low_accuracy', 'location_outside_boundary', 'location_invalid'].includes(failure.code ?? '')) {
          setLocationRetryAvailable(true);
        }
      }
      if (failure instanceof ApiError && (failure.code === 'mfa_challenge_expired' || failure.code === 'mfa_challenge_invalid')) {
        setChallenge(null); setPassword(''); setCode(''); setRecoveryCode('');
      }
    } finally { setWorking(false); }
  }
  return <AuthPanel title={challenge ? 'Verify your identity' : 'Welcome to EEV'}
    description={challenge ? 'Complete the second factor to finish signing in.' : 'Use your official email or employee ID. The server checks whether this account needs office location verification.'}>
    {expiredMessage && <p className="auth-notice" role="status">{expiredMessage}</p>}
    <form className="auth-form" onSubmit={submit}>
      {!challenge ? <>
        <label htmlFor="identity">Official email or employee ID</label>
        <input id="identity" value={identity} onChange={(event) => setIdentity(event.target.value)} autoComplete="username" required />
        <label htmlFor="password">Password</label>
        <input id="password" type="password" value={password} onChange={(event) => setPassword(event.target.value)} autoComplete="current-password" required />
      </> : <>
        <div className="auth-choice" role="group" aria-label="MFA method">
          <button type="button" aria-pressed={proofType === 'code'} onClick={() => setProofType('code')}>Authenticator</button>
          <button type="button" aria-pressed={proofType === 'recovery_code'} onClick={() => setProofType('recovery_code')}>Recovery code</button>
        </div>
        {proofType === 'code' ? <>
          <label htmlFor="mfa-code">6-digit authenticator code</label>
          <input id="mfa-code" value={code} onChange={(event) => setCode(event.target.value)} inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" required />
        </> : <>
          <label htmlFor="recovery-code">One-time recovery code</label>
          <input id="recovery-code" value={recoveryCode} onChange={(event) => setRecoveryCode(event.target.value)} autoComplete="off" required />
        </>}
      </>}
      {locationNote && !challenge && <p className="auth-notice" role="status">{locationNote}</p>}
      {error && <p className="form-error" role="alert">{error}</p>}
      <button className="primary-button" disabled={working}>{working ? locationPending ? 'Getting location…' : 'Checking account…' : challenge ? 'Verify and sign in' : 'Sign in'}</button>
      {locationRetryAvailable && !challenge && <button type="submit" className="secondary-button" disabled={working}>Retry location</button>}
    </form>
    {shutdownUrl && <a className="desktop-launch" href={shutdownUrl}>Notify the desktop companion to close</a>}
    {challenge ? <button type="button" className="text-button" onClick={() => { setChallenge(null); setCode(''); setRecoveryCode(''); setError(''); }}>Start again</button>
      : <div className="auth-links"><Link to="/activate-invitation">Activate an invitation</Link><Link to="/forgot-password">Forgot password?</Link></div>}
  </AuthPanel>;
}

function InvitationActivation() {
  const navigate = useNavigate(); const [token, setToken] = useState(queryCredential('token'));
  const [openedFromLink] = useState(Boolean(queryCredential('token')));
  const [email, setEmail] = useState(queryCredential('email'));
  const [password, setPassword] = useState(''); const [confirmation, setConfirmation] = useState('');
  const [otp, setOtp] = useState(''); const [otpNotice, setOtpNotice] = useState(''); const [otpWorking, setOtpWorking] = useState(false);
  const [error, setError] = useState(''); const [complete, setComplete] = useState(false); const [working, setWorking] = useState(false);
  useEffect(removeCredentialQuery, []);
  async function requestOtp() {
    if (!token.trim()) { setError('Enter the one-time activation code from the invitation email first.'); return; }
    setOtpWorking(true); setError(''); setOtpNotice('');
    try { const response = await requestFirstLoginOtp(token.trim()); setOtpNotice(`${response.message} It expires in ${Math.round(response.expires_in_seconds / 60)} minutes.`); }
    catch (failure) { setError(failure instanceof ApiError && failure.status >= 500 ? 'The activation code could not be sent right now. Try again later.' : failure instanceof ApiError ? failure.message : 'The activation code could not be sent.'); }
    finally { setOtpWorking(false); }
  }
  async function submit(event: FormEvent) {
    event.preventDefault(); setWorking(true); setError('');
    try { await activateInvitation(token.trim(), password, confirmation, email.trim(), otp.trim()); setComplete(true); setPassword(''); setConfirmation(''); setOtp(''); }
    catch (failure) { setError(failure instanceof ApiError && failure.status >= 500 ? 'Activation is temporarily unavailable. Try again later.' : failure instanceof ApiError ? failure.message : 'Activation could not be completed.'); }
    finally { setWorking(false); }
  }
  if (complete) return <AuthPanel title="Account activated" description="Your invitation was accepted. Sign in using your official email or employee ID.">
    <button className="primary-button" onClick={() => navigate('/', { replace: true })}>Go to sign in</button></AuthPanel>;
  return <AuthPanel title="Create your password" description="Open the invitation email link, or enter the official email and one-time activation code from that email. Your employee ID is not the code.">
    <form className="auth-form" onSubmit={submit}>
      <label htmlFor="invite-email">Official email{openedFromLink ? ' (optional for an older invitation link)' : ''}</label><input id="invite-email" type="email" value={email} onChange={(event) => setEmail(event.target.value)} autoComplete="email" required={!openedFromLink} />
      <label htmlFor="invite-token">One-time activation code from email</label><input id="invite-token" value={token} onChange={(event) => setToken(event.target.value.trim())} autoComplete="off" spellCheck={false} required />
      <label htmlFor="invite-otp">6-digit activation code (sent to your official email)</label><input id="invite-otp" value={otp} onChange={(event) => setOtp(event.target.value.replace(/\D/g, '').slice(0, 6))} autoComplete="one-time-code" inputMode="numeric" pattern="[0-9]{6}" maxLength={6} required />
      <button className="secondary-button" type="button" onClick={requestOtp} disabled={otpWorking || !token.trim()}>{otpWorking ? 'Sending…' : 'Send 6-digit code to my email'}</button>
      {otpNotice && <p className="auth-notice" role="status">{otpNotice}</p>}
      <label htmlFor="new-password">New password</label><input id="new-password" type="password" value={password} onChange={(event) => setPassword(event.target.value)} autoComplete="new-password" minLength={12} required />
      <label htmlFor="confirm-password">Confirm password</label><input id="confirm-password" type="password" value={confirmation} onChange={(event) => setConfirmation(event.target.value)} autoComplete="new-password" minLength={12} required />
      {error && <p className="form-error" role="alert">{error}</p>}
      <button className="primary-button" disabled={working}>{working ? 'Activating…' : 'Activate account'}</button>
    </form><div className="auth-links"><Link to="/">Back to sign in</Link></div>
  </AuthPanel>;
}

function PasswordRecovery({ reset = false }: { reset?: boolean }) {
  const navigate = useNavigate(); const [email, setEmail] = useState(queryCredential('email')); const [token, setToken] = useState(queryCredential('token'));
  const [password, setPassword] = useState(''); const [confirmation, setConfirmation] = useState('');
  const [error, setError] = useState(''); const [complete, setComplete] = useState(false); const [working, setWorking] = useState(false);
  useEffect(removeCredentialQuery, []);
  async function submit(event: FormEvent) {
    event.preventDefault(); setWorking(true); setError('');
    try {
      if (reset) { await resetPassword(email.trim(), token.trim(), password, confirmation); setPassword(''); setConfirmation(''); }
      else await requestPasswordReset(email.trim());
      setComplete(true);
    } catch (failure) {
      setError(failure instanceof ApiError && failure.status === 503 ? 'Password recovery is not configured right now. Contact HR or your administrator.'
        : failure instanceof ApiError ? failure.message : 'The request could not be completed.');
    } finally { setWorking(false); }
  }
  if (complete) return <AuthPanel title={reset ? 'Password updated' : 'Check your email'} description={reset ? 'Your password was updated. Any previous sessions and access tokens have been revoked.' : 'If the account is eligible, a recovery email will be sent.'}>
    <button className="primary-button" onClick={() => navigate('/', { replace: true })}>Return to sign in</button></AuthPanel>;
  return <AuthPanel title={reset ? 'Reset your password' : 'Recover your password'} description={reset ? 'Use the valid recovery link and choose a strong password.' : 'Enter your official email. The server does not reveal whether an account exists.'}>
    <form className="auth-form" onSubmit={submit}>
      <label htmlFor="recovery-email">Official email</label><input id="recovery-email" type="email" value={email} onChange={(event) => setEmail(event.target.value)} autoComplete="email" required />
      {reset && <>
        <label htmlFor="reset-token">Recovery token</label><input id="reset-token" value={token} onChange={(event) => setToken(event.target.value)} autoComplete="off" spellCheck={false} required />
        <label htmlFor="reset-password">New password</label><input id="reset-password" type="password" value={password} onChange={(event) => setPassword(event.target.value)} autoComplete="new-password" minLength={12} required />
        <label htmlFor="reset-confirmation">Confirm password</label><input id="reset-confirmation" type="password" value={confirmation} onChange={(event) => setConfirmation(event.target.value)} autoComplete="new-password" minLength={12} required />
      </>}
      {error && <p className="form-error" role="alert">{error}</p>}
      <button className="primary-button" disabled={working}>{working ? 'Submitting…' : reset ? 'Update password' : 'Send recovery link'}</button>
    </form><div className="auth-links"><Link to="/">Back to sign in</Link></div>
  </AuthPanel>;
}

function PublicAuthentication({ onAuthenticated, expiredMessage, shutdownUrl }: { onAuthenticated: (response: AuthenticationResponse) => Promise<void>; expiredMessage?: string; shutdownUrl?: string | null }) {
  // The login download button always shows: on the login page the
  // desktop is by definition not connected to a signed-in session, and
  // stale paired/installer flags used to hide it forever (audit).
  return <><div className="public-desktop-download">{desktopDownloadUrl
    ? <a href={desktopDownloadUrl} onClick={() => rememberDesktopInstallerRequested()}>Download EEV Workforce for Windows</a>
    : <small>Desktop installer is not published yet. Contact your administrator.</small>}</div><Routes>
    <Route path="/activate-invitation" element={<InvitationActivation />} />
    <Route path="/forgot-password" element={<PasswordRecovery />} />
    <Route path="/reset-password" element={<PasswordRecovery reset />} />
    <Route path="*" element={<Login onSuccess={onAuthenticated} expiredMessage={expiredMessage} shutdownUrl={shutdownUrl ?? undefined} />} />
  </Routes></>;
}

function WorkspaceSelection({ user, onSelect, busy }: { user: CurrentUser; onSelect: (workspaceId: number) => void; busy: boolean }) {
  const [workspaceId, setWorkspaceId] = useState(String(user.workspaces[0]?.id ?? ''));
  return <AuthPanel title="Choose a workspace" description="Only roles returned by the server are available for this account.">
    {user.workspaces.length === 0 ? <p className="form-error" role="alert">No authorized workspace is available. Contact an administrator.</p> : <>
      {user.workspaces.length === 1 ? <p className="auth-notice">Continue to your assigned {user.workspaces[0].name} workspace.</p> : <div className="auth-form">
        <label htmlFor="workspace-choice">Workspace</label><select id="workspace-choice" value={workspaceId} onChange={(event) => setWorkspaceId(event.target.value)}>
          {user.workspaces.map((workspace) => <option key={workspace.id} value={workspace.id}>{workspace.name}</option>)}
        </select>
      </div>}<button className="primary-button" disabled={busy || !workspaceId} onClick={() => onSelect(Number(workspaceId))}>{busy ? 'Continuing…' : 'Continue'}</button>
    </>}
  </AuthPanel>;
}

export function DesktopHandoffNotice({ handoff, availableDevices, canPair, desktopHeartbeatFresh, readinessState, handoffError, retryAt = 0, connectStatus, connectError, connectLaunchUrl, allowConnectWithoutDevice = false, preferredDeviceId, onConnect, onCancelConnect }: { handoff: DesktopHandoff | null; availableDevices: { id: number; name: string }[]; canPair: boolean; desktopHeartbeatFresh: boolean; readinessState?: string; handoffError?: string; retryAt?: number; connectStatus: DesktopConnectStatus; connectError: string; connectLaunchUrl: string | null; allowConnectWithoutDevice?: boolean; preferredDeviceId?: number; onConnect: (deviceId?: number) => void; onCancelConnect?: () => void }) {
  const [deviceId, setDeviceId] = useState('');
  const [copiedUrl, setCopiedUrl] = useState('');
  const [handoffClock, setHandoffClock] = useState(Date.now);
  useEffect(() => {
    if (!retryAt) return;
    const timer = window.setInterval(() => setHandoffClock(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [retryAt]);
  const copyLink = async (value: string, label: string): Promise<boolean> => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedUrl(`${label} copied — paste into the EEV Desktop Companion window and choose Connect.`);
      return true;
    } catch {
      setCopiedUrl(`Copy this link into EEV Desktop Companion: ${value}`);
      return false;
    }
  };

  // Connected: one short line, no actions. The topbar already shows the
  // live Desktop Sync state; this is the banner's "connected" state.
  if (desktopHeartbeatFresh) return <section className="desktop-handoff" aria-label="Desktop companion status">
    <div><strong>Desktop companion</strong><p role="status">Desktop connected</p></div>
  </section>;
  if (!handoff) return null;

  const connecting = connectStatus === 'connecting' || connectStatus === 'launched';
  // The copy fallback must hand over the CURRENT session link, not the
  // link from the first connect attempt: every fresh handoff invalidates
  // the previous one server-side, so a stale copied link always fails
  // with "invalid, expired or already used" (Dec 2026 incident — the
  // portal kept issuing fresh handoffs while the copy button kept
  // serving the first one, and the companion rejected every paste).
  const handoffLaunchUrl = handoff?.status === 'launch_ready' ? safeDesktopLaunchUrl(handoff.launch_url) : null;
  const handoffExpiry = Date.parse(handoff?.expires_at_utc ?? '');
  const handoffLinkFresh = handoffLaunchUrl !== null && (!Number.isFinite(handoffExpiry) || handoffExpiry > Date.now());
  const copyLaunchUrl = (handoffLinkFresh ? handoffLaunchUrl : null) ?? connectLaunchUrl;
  const needsDeviceSelection = handoff.status === 'device_selection_required';
  // One-click Connect is never disabled just because several devices
  // exist: default to the preferred/remembered/most-recent device and
  // let the picker override it.
  const selectableDevices = availableDevices.length > 0 ? availableDevices : handoff.devices ?? [];
  const defaultDeviceId = preferredDeviceId
    ?? rememberedDesktopDeviceId()
    ?? selectableDevices[0]?.id;
  const selectedDeviceId = deviceId ? Number(deviceId)
    : selectableDevices.some((device) => device.id === defaultDeviceId) ? defaultDeviceId : undefined;
  const cooldownSeconds = retryAt > handoffClock ? Math.ceil((retryAt - handoffClock) / 1000) : 0;
  let message = 'Desktop status could not be confirmed. Portal sign-in remains available; attendance stays locked until the companion is ready.';
  if (connecting) message = 'Connecting EEV Desktop… Keep the companion app open; this check repeats automatically.';
  else if (handoff.status === 'checking') message = 'Checking the server for a paired desktop and fresh heartbeat…';
  else if (readinessState === 'not_registered' || readinessState === 'not_paired' || handoff.status === 'not_paired') message = 'No EEV desktop is paired to this account yet. Connect it once to enable attendance.';
  else if (readinessState === 'stale') message = 'Your paired EEV desktop heartbeat is stale. Connect it again to resume attendance.';
  else if (readinessState === 'not_connected' || readinessState === 'expired_link') message = 'Your paired EEV desktop is not connected. Connect it to enable attendance.';
  else if (readinessState === 'another_device_connected') message = 'Another device is connected to this account. This computer is not paired — pair this device to clock in here.';
  else if (readinessState === 'device_mismatch') message = 'A different paired desktop is connected. Connect this device to link it to your session.';
  else if (handoff.status === 'launch_ready') message = 'Your paired desktop is ready to connect. Keep EEV Workforce open.';
  else if (needsDeviceSelection) message = 'Choose one of your paired devices, then connect it.';
  else if (handoff.status === 'unavailable') message = 'Desktop connection is unavailable. Portal sign-in remains available; attendance stays locked until the companion is ready.';
  if (cooldownSeconds > 0) message = `The server is cooling down desktop reconnect requests. It will retry automatically in ${cooldownSeconds}s. Keep the portal and companion open.`;
  return <section className="desktop-handoff" aria-label="Desktop companion status">
    <div><strong>Desktop companion</strong><p role="status">{message}</p></div>
    {canPair && !connecting && <button type="button" className="primary-button" disabled={cooldownSeconds > 0 || handoff.status === 'checking'} onClick={() => onConnect(allowConnectWithoutDevice ? undefined : selectedDeviceId)}>{cooldownSeconds > 0 ? `Retry in ${cooldownSeconds}s` : handoff.status === 'checking' ? 'Checking…' : readinessState === 'another_device_connected' ? 'Pair this device' : 'Connect EEV Desktop'}</button>}
    {canPair && connecting && <><button type="button" className="primary-button" disabled>Connecting…</button>{onCancelConnect && <button type="button" className="text-button" onClick={onCancelConnect}>Cancel</button>}</>}
    {!canPair && <p className="status">Desktop pairing needs the manage-own-devices permission for this workspace.</p>}
    {connectError && !connecting && <p className="inline-error" role="alert">{connectError}</p>}
    {copyLaunchUrl && (connecting || connectStatus === 'failed') && <div className="desktop-actions"><button type="button" className="text-button" onClick={() => void copyLink(copyLaunchUrl, 'Desktop link')}>Link not opening? Copy it</button></div>}
    {!allowConnectWithoutDevice && (availableDevices.length > 1 || needsDeviceSelection) && selectableDevices.length > 0 && <div className="desktop-actions">
      <select aria-label="Paired desktop device" value={selectedDeviceId ?? ''} onChange={(event) => setDeviceId(event.target.value)}>
        {selectableDevices.map((device) => <option value={device.id} key={device.id}>{device.name}</option>)}
      </select>
    </div>}
    {desktopDownloadUrl && <a className="desktop-launch" href={desktopDownloadUrl} onClick={() => rememberDesktopInstallerRequested()}>Download EEV Workforce desktop installer</a>}
    {handoff.status === 'not_paired' && !desktopDownloadUrl && <small>The desktop installer has not been published to this portal yet.</small>}
    {handoffError && <p className="inline-error" role="alert">{handoffError}</p>}
    {copiedUrl && <p className="status" role="status">{copiedUrl}</p>}
  </section>;
}

export function sessionExpiredMessage(detail?: SessionExpiredDetail | null): string {
  if (detail?.code === 'session_replaced') {
    return 'This account was signed in on another device. Sign in again to use this browser.';
  }
  return 'Your session expired or access was revoked. Sign in again to continue.';
}

export function App() {
  const queryClient = useQueryClient(); const navigate = useNavigate(); const location = useLocation();
  const [theme, setTheme] = useState<ThemeChoice>(loadTheme); const [themeOpen, setThemeOpen] = useState(false);
  // Binary light/dark override (Dec 2026, spec-gaps Group 4): null keeps the
  // customised theme; 'light'/'dark' forces that pairing (see theme.ts).
  const [colorMode, setColorMode] = useState<ColorMode | null>(loadColorMode);
  const [menuOpen, setMenuOpen] = useState(false); const [switchError, setSwitchError] = useState('');
  const [logoutError, setLogoutError] = useState(''); const [authNotice, setAuthNotice] = useState('');
  const [logoutPending, setLogoutPending] = useState(false);
  const logoutLock = useRef(false);
  const [desktopHandoff, setDesktopHandoff] = useState<DesktopHandoff | null>(null);
  const [desktopOnboardingDismissed, setDesktopOnboardingDismissed] = useState(false);
  const [desktopHandoffError, setDesktopHandoffError] = useState('');
  const [mfaNagUrl, setMfaNagUrl] = useState<string | null>(null);
  const [autoReconnectTick, setAutoReconnectTick] = useState(0);
  // Auto-reconnect latch: one attempt per user:workspace:action:state:
  // device transition, reset on login/logout/workspace switch.
  const autoReconnectLatchRef = useRef<Set<string>>(new Set());
  const autoReconnectLastAttemptRef = useRef(0);
  const previousUserIdRef = useRef<number | null>(null);
  const [desktopHandoffRetryAt, setDesktopHandoffRetryAt] = useState(0);
  const desktopHandoffRetryAtRef = useRef(0);
  const desktopHandoffRequestInFlightRef = useRef(false);
  const [desktopShutdownUrl, setDesktopShutdownUrl] = useState<string | null>(null);
  const [searchTerm, setSearchTerm] = useState('');
  const [searchOpen, setSearchOpen] = useState(false);
  const searchInputRef = useRef<HTMLInputElement | null>(null);
  const userQuery = useQuery({ queryKey: ['me'], queryFn: currentUser, staleTime: 60_000, refetchOnWindowFocus: false });
  const user = userQuery.data; const workspace = user?.active_workspace ?? null;
  const role = roleFromWorkspace(workspace); const items = role ? navigation[role] : [];
  useEffect(() => {
    if (!user || user.initial_setup_required || role !== 'Employee') return;
    const pauseOnPageExit = () => pauseCurrentTaskTimerOnTabExit();
    window.addEventListener('pagehide', pauseOnPageExit);
    return () => window.removeEventListener('pagehide', pauseOnPageExit);
  }, [user, role]);
  const hasUserOnboardingStage = typeof user?.onboarding_stage === 'string' && user.onboarding_stage !== '';
  const onboardingQuery = useQuery({
    queryKey: ['onboarding'],
    queryFn: onboardingStatus,
    enabled: Boolean(user && !user.initial_setup_required && !hasUserOnboardingStage),
    staleTime: 300_000,
    refetchOnWindowFocus: false,
  });
  const onboardingAllowed = onboardingDashboardAllowed(user?.onboarding_stage ?? onboardingQuery.data?.stage ?? '');
  const accessQuery = useQuery({
    queryKey: ['portal-access', user?.id, workspace?.id],
    queryFn: () => api<{ data: { unread: number } }>('/api/v1/notifications/counts'),
    enabled: Boolean(user && !user.initial_setup_required && role),
    staleTime: 60_000,
    retry: false,
    refetchInterval: 90_000,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: false,
  });
  useEffect(() => {
    if (!user || user.initial_setup_required || !role) return;
    if (role === 'Employee') {
      void import('./EmployeeWorkspace');
      void import('./EmployeeWorkspacePages');
    } else {
      void import('./RoleWorkspacePages');
    }
    if (onboardingAllowed && location.pathname === '/') {
      const dashKey = role === 'Employee' ? ['workspace-dashboard', 'Employee'] : ['role-dashboard', role];
      void queryClient.prefetchQuery({ queryKey: dashKey, queryFn: () => api('/api/v1/dashboard'), staleTime: 120_000 });
    }
  }, [user, role, onboardingAllowed, location.pathname, queryClient]);
  const desktopPresenceQuery = useQuery({
    queryKey: ['employee-dashboard-desktop-presence', user?.id, workspace?.id],
    queryFn: () => api<{ data?: { device_id?: number | null; connection_state?: string; work_state?: string; last_heartbeat_at_utc?: string | null; today_productivity_percent?: number | null }[] }>('/api/v1/desktop/presence?per_page=5'),
    enabled: Boolean(user && !user.initial_setup_required && role === 'Employee' && onboardingAllowed),
    staleTime: 10_000,
    refetchInterval: (q) => (q.state.error instanceof ApiError && q.state.error.status === 426 ? false : 15_000),
    refetchIntervalInBackground: false,
    retry: false,
  });
  // Shared readiness truth (desktopReadiness.ts): banner, topbar,
  // EmployeeWorkspace and TaskTimer all resolve through the same hook.
  // Every role can pair + clock in (TL/Manager dual-role); gating this to
  // Employee left the banner permanently "not connected" for other roles
  // and looped auto-handoff issuance (overnight audit 2026-12-14).
  const { query: desktopReadinessQuery, readiness: desktopReadiness } = useDesktopReadiness({
    enabled: Boolean(user && !user.initial_setup_required && onboardingAllowed && workspace?.permissions.includes('desktop.devices.manage-own')),
  });
  const effective = useMemo(() => effectiveTheme(theme, colorMode), [theme, colorMode]);
  const style = useMemo(() => themeStyles(effective), [effective]);
  const flatDark = useMemo(() => isFlatDarkTheme(effective), [effective]);
  const desktopDevicesQuery = useQuery({
    queryKey: ['desktop-devices', user?.id, workspace?.id],
    queryFn: ownDesktopDevices,
    enabled: Boolean(user && !user.initial_setup_required && onboardingAllowed && workspace?.permissions.includes('desktop.devices.manage-own')),
    staleTime: 5_000,
    refetchInterval: 10_000,
    refetchIntervalInBackground: false,
    refetchOnWindowFocus: true,
  });
  const activeDesktopDevices = useMemo(
    () => desktopDevicesQuery.data?.filter((device) => device.status === 'active') ?? [],
    [desktopDevicesQuery.data],
  );
  const readinessData = desktopReadinessQuery.data?.data;
  const preferredDesktopDeviceId = preferredLiveDesktopDeviceId(
    activeDesktopDevices, getLastDesktopDeviceId(), readinessData?.max_age_seconds ?? 90,
  ) ?? [...activeDesktopDevices].sort((a, b) =>
    Date.parse(b.last_heartbeat_at_utc ?? '') - Date.parse(a.last_heartbeat_at_utc ?? ''))[0]?.id;
  const connectedToDifferentDevice = desktopReadiness.reason === 'device_mismatch';
  const desktopOnline = desktopReadiness.connected;
  const desktopHeartbeatFresh = desktopOnline;
  // Presence may only decorate the verified-connected device; a raw
  // first row must never print Online/System active on its own.
  const livePresenceDevice = presenceRowForReadiness(desktopPresenceQuery.data?.data, desktopReadiness);
  // First-login desktop onboarding: Employee workspace only, after the
  // sign-in / initial-setup / onboarding gates above have passed, and only
  // while no desktop device is paired and the desktop is not connected.
  // Skipping sets a per-browser flag; dismissing hides it for this session.
  const desktopAbandoned = isDesktopAbandoned(readinessData);
  const showDesktopOnboarding = (role === 'Employee' || role === 'Team Leader' || role === 'Manager')
    && onboardingAllowed
    && Boolean(workspace?.permissions.includes('desktop.devices.manage-own'))
    && desktopDevicesQuery.isSuccess && (activeDesktopDevices.length === 0 || desktopAbandoned)
    && desktopReadinessQuery.isSuccess && !desktopOnline
    && !desktopOnboardingDismissed && !isDesktopOnboardingSkipped(user?.id);
  const restoredDesktopHandoff: DesktopHandoff = useMemo(() => desktopDevicesQuery.isSuccess
    ? activeDesktopDevices.length === 0 ? { status: 'not_paired' } : {
      status: 'device_selection_required',
      devices: activeDesktopDevices.map((device) => ({ id: device.id, name: `${device.device_name} (Device ${device.id})` })),
    }
    : { status: desktopDevicesQuery.isFetching ? 'checking' : 'unavailable' },
  [desktopDevicesQuery.isSuccess, desktopDevicesQuery.isFetching, activeDesktopDevices]);
  useEffect(() => { saveTheme(theme); }, [theme]);
  useEffect(() => { saveColorMode(colorMode); }, [colorMode]);
  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        searchInputRef.current?.focus();
        setSearchOpen(true);
      } else if (event.key === 'Escape') {
        setSearchOpen(false);
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, []);
  useEffect(() => {
    if (!user || user.initial_setup_required || !role || !onboardingAllowed) return;
    const isSecureOrLoopback = window.location.protocol === 'https:'
      || ['127.0.0.1', 'localhost', '::1'].includes(window.location.hostname);
    if (!isSecureOrLoopback) return;
    let active = true;
    let timer = 0;
    const sendPulse = async () => {
      if (!active) return;
      let nextMs = 60_000;
      try {
        const res = await api<{ data?: { next_pulse_after_seconds?: number } }>('/api/v1/desktop/session-pulse', { method: 'POST', body: '{}' });
        const sec = Number(res.data?.next_pulse_after_seconds ?? 60);
        if (Number.isFinite(sec) && sec >= 15 && sec <= 300) nextMs = sec * 1000;
      } catch (failure) {
        if (failure instanceof ApiError && (failure.status === 401 || failure.status === 426)) return;
      }
      if (active) timer = window.setTimeout(() => { void sendPulse(); }, nextMs);
    };
    timer = window.setTimeout(() => { void sendPulse(); }, 30_000);
    return () => { active = false; window.clearTimeout(timer); };
  }, [user, role, onboardingAllowed]);
  // One-click desktop connect (Dec 2026): the single shared flow for the
  // dashboard "Connect EEV Desktop" button, the first-login wizard and the
  // automatic auto-pair on login — auto-pair, open the deep link via
  // window.location, poll desktop status until connected.
  const desktopConnect = useDesktopConnect({
    onConnected: () => { rememberDesktopPairedOnThisBrowser(user?.id); },
  });
  const desktopConnectConnect = desktopConnect.connect;
  const desktopConnectOpenLaunchUrl = desktopConnect.openLaunchUrl;
  // A failed connect error belongs to the situation it came from. Once the
  // signed-in user, the workspace, or the server-reported desktop state
  // changes, the old error is stale and must not keep showing — a 426 from
  // before the live TLS fix kept displaying after the server was fixed
  // (Dec 2026) because nothing cleared it.
  const desktopConnectContextRef = useRef<string | undefined>(undefined);
  useEffect(() => {
    const context = `${user?.id ?? ''}:${workspace?.id ?? ''}:${readinessData?.state ?? ''}`;
    if (desktopConnectContextRef.current !== undefined && desktopConnectContextRef.current !== context) {
      desktopConnect.clearError();
    }
    desktopConnectContextRef.current = context;
  }, [user?.id, workspace?.id, readinessData?.state, desktopConnect.clearError]);
  // Flag lifecycle (audit): server says not connected -> paired +
  // installer + wizard-skip flags clear, so download/connect/wizard
  // paths reappear. Verified connected -> paired flag (re)bound to
  // this user and this browser remembers the connected device.
  useEffect(() => {
    if (!user || !desktopReadinessQuery.isSuccess) return;
    if (readinessData?.connected === false) {
      clearDesktopBrowserFlags();
    } else if (desktopOnline) {
      rememberDesktopPairedOnThisBrowser(user.id);
      rememberLastDesktopDeviceId(desktopReadiness.deviceId);
    }
  }, [user, desktopReadinessQuery.isSuccess, readinessData?.connected, desktopOnline, desktopReadiness.deviceId]);
  // User change on this browser: previous user's flags/latches die here.
  useEffect(() => {
    const nextUserId = user?.id ?? null;
    if (clearDesktopFlagsOnUserChange(previousUserIdRef.current, nextUserId)) {
      autoReconnectLatchRef.current.clear();
      setDesktopOnboardingDismissed(false);
      setMfaNagUrl(null);
    }
    if (nextUserId) previousUserIdRef.current = nextUserId;
  }, [user?.id]);
  useEffect(() => {
    const expired = (event: Event) => {
      const hadVerifiedSession = Boolean(queryClient.getQueryData(['me']));
      if (!hadVerifiedSession) return;
      const detail = (event as CustomEvent<SessionExpiredDetail>).detail;
      queryClient.clear(); setDesktopHandoff(null);
      clearDesktopBrowserFlags();
      autoReconnectLatchRef.current.clear();
      setAuthNotice((current) => current || sessionExpiredMessage(detail));
    };
    window.addEventListener('eev:session-expired', expired);
    return () => window.removeEventListener('eev:session-expired', expired);
  }, [queryClient]);

  const changeWorkspace = useMutation({ mutationFn: switchWorkspace, onSuccess: async (active) => {
    setDesktopHandoff(null);
    autoReconnectLatchRef.current.clear();
    autoHandoffRetryCountRef.current = 0;
    queryClient.removeQueries({ predicate: (query) => query.queryKey[0] !== 'me' });
    queryClient.setQueryData<CurrentUser>(['me'], (previous) => previous ? { ...previous, active_workspace: active } : previous);
    await queryClient.invalidateQueries({ queryKey: ['me'] }); navigate('/'); setSwitchError(''); setMenuOpen(false);
  }, onError: () => setSwitchError('Workspace could not be changed. The server authorizes every workspace selection.') });
  const mutateWorkspace = changeWorkspace.mutate;
  useEffect(() => {
    if (user && !user.initial_setup_required && !role && user.workspaces.length === 1 && changeWorkspace.isIdle) {
      mutateWorkspace(user.workspaces[0].id);
    }
  }, [user, role, changeWorkspace.isIdle, mutateWorkspace]);
  const autoHandoffRetryCountRef = useRef(0);
  const refreshDesktop = useMutation({
    mutationFn: (deviceId?: number) => issueDesktopHandoff(deviceId),
    retry: (failureCount, error) => failureCount < 2 && (!(error instanceof ApiError) || error.status >= 500),
    retryDelay: (attempt) => Math.min(1000 * 2 ** attempt, 4000),
    onSuccess: (handoff, requestedDeviceId) => {
      desktopHandoffRetryAtRef.current = 0;
      setDesktopHandoffRetryAt(0);
      setDesktopHandoffError('');
      const resolvedDeviceId = requestedDeviceId ?? (activeDesktopDevices.length === 1 ? activeDesktopDevices[0].id : undefined);
      rememberLastDesktopDeviceId(resolvedDeviceId);
      setDesktopHandoff(handoff);
      void queryClient.invalidateQueries({ queryKey: ['desktop-readiness-status'] });
      void queryClient.invalidateQueries({ queryKey: ['employee-dashboard-desktop-presence'] });
    },
    onError: async (error, requestedDeviceId) => {
      if (error instanceof ApiError && error.status === 404 && requestedDeviceId !== undefined) {
        try { clearRememberedDesktopDeviceId(window.localStorage, requestedDeviceId); } catch { /* Keep recovery available when browser storage is blocked. */ }
        setDesktopHandoffError('');
        await Promise.allSettled([
          queryClient.invalidateQueries({ queryKey: ['desktop-devices', user?.id, workspace?.id] }),
          queryClient.invalidateQueries({ queryKey: ['desktop-readiness-status'] }),
          queryClient.invalidateQueries({ queryKey: ['employee-dashboard-desktop-presence'] }),
        ]);
        setDesktopHandoff(null);
        return;
      }
      setDesktopHandoff({ status: 'unavailable' });
      if (error instanceof ApiError && error.status === 429) {
        const retryAfterSeconds = Math.max(1, Math.min(300, error.retryAfterSeconds ?? 60));
        const retryAt = Date.now() + retryAfterSeconds * 1000;
        desktopHandoffRetryAtRef.current = retryAt;
        setDesktopHandoffRetryAt(retryAt);
        setDesktopHandoffError('The server temporarily limited reconnect attempts. EEV will retry automatically after the cooldown.');
      } else {
        desktopHandoffRetryAtRef.current = 0;
        setDesktopHandoffRetryAt(0);
        setDesktopHandoffError(error instanceof ApiError ? `Desktop reconnect failed (HTTP ${error.status}): ${error.message}` : 'Desktop reconnect failed. Check your network connection and try again.');
      }
    },
    onSettled: () => {
      desktopHandoffRequestInFlightRef.current = false;
    },
  });
  const refreshDesktopMutate = refreshDesktop.mutate;
  const requestDesktopHandoff = useCallback((deviceId?: number) => {
    if (desktopHandoffRequestInFlightRef.current || desktopHandoffRetryAtRef.current > Date.now()) return;
    const resolvedDeviceId = deviceId ?? getLastDesktopDeviceId()
      ?? (activeDesktopDevices.length === 1 ? activeDesktopDevices[0].id : undefined);
    desktopHandoffRetryAtRef.current = 0;
    setDesktopHandoffRetryAt(0);
    setDesktopHandoffError('');
    setDesktopHandoff({ status: 'checking' });
    desktopHandoffRequestInFlightRef.current = true;
    refreshDesktopMutate(resolvedDeviceId);
  }, [activeDesktopDevices, refreshDesktopMutate]);
  // A connect clicked while the paired device had no fresh session link
  // yet: open the link as soon as the handoff request returns it.
  const connectPendingRef = useRef(false);
  const handleDesktopConnect = useCallback((deviceId?: number) => {
    if (desktopConnect.status === 'connecting' || desktopConnect.status === 'launched') return;
    // The device the user (or auto-reconnect) chose is this browser's
    // bound device: readiness must match it, not any device.
    rememberLastDesktopDeviceId(deviceId);
    // Abandoned desktop (stale heartbeat past the server's 10-minute
    // auto-replace window, or never registered): a session link cannot
    // revive it — the companion that owns it is gone. Auto-pair instead;
    // the server auto-revokes the stale device and issues a fresh
    // pairing link. Without this, the button below kept opening a
    // session link for the dead device and the fresh companion kept
    // answering "Not paired".
    if (isDesktopAbandoned(readinessData) || readinessData?.another_device_connected === true
      || readinessData?.state === 'another_device_connected') {
      // Another machine's companion is the paired one: a session
      // link for it cannot pair THIS computer. Auto-pair this device
      // instead (replace_existing revokes the other pairing).
      void desktopConnectConnect();
      void queryClient.invalidateQueries({ queryKey: ['desktop-devices'] });
      return;
    }
    const handoff = desktopHandoff ?? restoredDesktopHandoff;
    const url = safeDesktopLaunchUrl(handoff?.launch_url);
    const expiry = Date.parse(handoff?.expires_at_utc ?? '');
    const expired = handoff?.status === 'launch_ready' && (!Number.isFinite(expiry) || expiry <= Date.now());
    if (url && !expired) {
      desktopConnectOpenLaunchUrl(url);
      return;
    }
    if (activeDesktopDevices.length > 0) {
      // Paired device, no fresh session link yet: request one and open it
      // when it arrives (see the pending effect below). Auto-pair would
      // 409 here while a fresh device is paired.
      connectPendingRef.current = true;
      requestDesktopHandoff(deviceId);
      return;
    }
    void desktopConnectConnect();
    void queryClient.invalidateQueries({ queryKey: ['desktop-devices'] });
  }, [desktopHandoff, restoredDesktopHandoff, activeDesktopDevices.length, desktopConnect.status, desktopConnectConnect, desktopConnectOpenLaunchUrl, requestDesktopHandoff, queryClient, readinessData]);
  useEffect(() => {
    if (!connectPendingRef.current) return;
    if (desktopHandoff?.status === 'unavailable') {
      connectPendingRef.current = false;
      return;
    }
    const url = safeDesktopLaunchUrl(desktopHandoff?.launch_url);
    const expiry = Date.parse(desktopHandoff?.expires_at_utc ?? '');
    if (!url || (desktopHandoff?.status === 'launch_ready' && (!Number.isFinite(expiry) || expiry <= Date.now()))) return;
    connectPendingRef.current = false;
    desktopConnectOpenLaunchUrl(url);
  }, [desktopHandoff, desktopConnectOpenLaunchUrl]);
  useEffect(() => {
    if (!desktopHandoffRetryAt) return;
    const delay = desktopHandoffRetryAt - Date.now();
    if (delay <= 0) {
      if (desktopHandoffRetryAtRef.current === desktopHandoffRetryAt) {
        desktopHandoffRetryAtRef.current = 0;
        setDesktopHandoffRetryAt(0);
        setDesktopHandoffError('');
        setDesktopHandoff(null);
      }
      return;
    }
    const timer = window.setTimeout(() => {
      if (desktopHandoffRetryAtRef.current !== desktopHandoffRetryAt) return;
      desktopHandoffRetryAtRef.current = 0;
      setDesktopHandoffRetryAt(0);
      setDesktopHandoffError('');
      setDesktopHandoff(null);
    }, delay);
    return () => window.clearTimeout(timer);
  }, [desktopHandoffRetryAt]);
  useEffect(() => {
    if (desktopHeartbeatFresh || desktopHandoff?.status !== 'launch_ready' || autoHandoffRetryCountRef.current >= 1) return;
    const expiresAt = Date.parse(desktopHandoff.expires_at_utc ?? '');
    if (!Number.isFinite(expiresAt)) return;
    const timer = window.setTimeout(() => {
      autoHandoffRetryCountRef.current += 1;
      setDesktopHandoff((current) => current === desktopHandoff ? null : current);
    }, Math.max(0, expiresAt - Date.now() + 100));
    return () => window.clearTimeout(timer);
  }, [desktopHandoff, desktopHeartbeatFresh]);
  // Auto-reconnect (audit): every role with the manage-own permission,
  // not just Employee. No active/abandoned device -> auto-pair. Paired
  // but not_connected/expired_link/stale/mismatched -> issue AND open a
  // session handoff for the preferred device. Once per state
  // transition (latch keyed user:workspace:action:state:device) with a
  // cooldown so flapping states cannot spam the server; the latch
  // resets on login/logout/workspace switch/user change.
  useEffect(() => {
    void autoReconnectTick;
    if (!user || user.initial_setup_required || !role || !onboardingAllowed) return;
    if (!workspace?.permissions.includes('desktop.devices.manage-own')) return;
    if (!desktopDevicesQuery.isSuccess || !desktopReadinessQuery.isSuccess) return;
    if (desktopOnline) return;
    if (desktopConnect.status === 'connecting' || desktopConnect.status === 'launched') return;
    if (desktopHandoffRetryAt > Date.now()) return;
    const action = decideAutoReconnect({
      readiness: desktopReadiness,
      hasActiveDevice: activeDesktopDevices.length > 0,
      abandoned: desktopAbandoned,
    });
    if (action === 'none') return;
    const targetDeviceId = action === 'session_handoff' ? preferredDesktopDeviceId : undefined;
    if (action === 'session_handoff' && !targetDeviceId) return;
    const key = autoReconnectKey({
      userId: user.id,
      workspaceId: workspace?.id,
      action,
      state: desktopReadiness.state,
      reason: desktopReadiness.reason,
      deviceId: targetDeviceId,
    });
    if (autoReconnectLatchRef.current.has(key)) return;
    const cooldownMs = 15_000 - (Date.now() - autoReconnectLastAttemptRef.current);
    if (autoReconnectLastAttemptRef.current > 0 && cooldownMs > 0) {
      const timer = window.setTimeout(() => setAutoReconnectTick((tick) => tick + 1), cooldownMs);
      return () => window.clearTimeout(timer);
    }
    autoReconnectLatchRef.current.add(key);
    autoReconnectLastAttemptRef.current = Date.now();
    if (action === 'auto_pair') {
      void desktopConnectConnect();
      void queryClient.invalidateQueries({ queryKey: ['desktop-devices'] });
    } else {
      handleDesktopConnect(targetDeviceId);
    }
  }, [
    autoReconnectTick,
    user,
    role,
    workspace,
    onboardingAllowed,
    desktopDevicesQuery.isSuccess,
    desktopReadinessQuery.isSuccess,
    desktopOnline,
    desktopReadiness,
    desktopAbandoned,
    activeDesktopDevices.length,
    preferredDesktopDeviceId,
    desktopConnect.status,
    desktopConnectConnect,
    desktopHandoffRetryAt,
    handleDesktopConnect,
    queryClient,
  ]);

  async function completeAuthentication(response: AuthenticationResponse): Promise<void> {
    queryClient.clear(); setAuthNotice(''); setDesktopShutdownUrl(null); setSwitchError(''); setLogoutError(''); setDesktopHandoffError('');
    setDesktopOnboardingDismissed(false);
    autoReconnectLatchRef.current.clear();
    autoReconnectLastAttemptRef.current = 0;
    // MFA grace mode: login succeeded, nag visibly to enrol.
    setMfaNagUrl(response.mfa_required ? (response.mfa_enrol_url ?? '/security') : null);
    desktopHandoffRetryAtRef.current = 0;
    setDesktopHandoffRetryAt(0);
    autoHandoffRetryCountRef.current = 0;
    const authenticatedUser = await currentUser();
    queryClient.setQueryData(['me'], authenticatedUser);
    const authenticatedRole = roleFromWorkspace(authenticatedUser.active_workspace);
    if (authenticatedRole === 'Employee' || authenticatedRole === 'Team Leader' || authenticatedRole === 'Manager') {
      requestFirstDesktopInstallerDownload(authenticatedUser.id);
    }
    if (authenticatedUser.initial_setup_required) {
      setDesktopHandoff(null);
      navigate('/', { replace: true });
      return;
    }
    const onboarding = authenticatedUser.onboarding_stage && onboardingDashboardAllowed(authenticatedUser.onboarding_stage)
      ? { stage: authenticatedUser.onboarding_stage, review_notes: null }
      : await onboardingStatus();
    queryClient.setQueryData(['onboarding'], onboarding);
    if (['not_required', 'approved'].includes(onboarding.stage)) {
      const loginHandoff = response.desktop_companion ?? null;
      const rememberedDeviceId = getLastDesktopDeviceId();
      const rememberedDeviceIsAvailable = loginHandoff?.status === 'device_selection_required'
        && loginHandoff.devices?.some((device) => device.id === rememberedDeviceId);
      // Let the single auto-handoff effect request the preferred paired device.
      // Issuing here as well races that effect and burns the server's reconnect limit.
      setDesktopHandoff(!loginHandoff || rememberedDeviceIsAvailable ? null : loginHandoff);
    } else {
      setDesktopHandoff(null);
    }
    navigate('/', { replace: true });
  }

  async function signOut(): Promise<void> {
    if (logoutLock.current) return;
    logoutLock.current = true;
    setLogoutPending(true);
    setLogoutError('');
    try {
      const result = await logout();
      const shutdownUrl = safeDesktopShutdownUrl(result?.shutdown_url);
      clearDesktopBrowserFlags(); clearWasSignedIn();
      autoReconnectLatchRef.current.clear(); setMfaNagUrl(null);
      queryClient.clear(); setDesktopHandoff(null); setDesktopShutdownUrl(shutdownUrl);
      setAuthNotice('You are signed out. Desktop synchronization or an unfinished work summary did not delay logout.');
      navigate('/', { replace: true });
    } catch (failure) {
      if (failure instanceof ApiError && failure.status === 401) {
        clearDesktopBrowserFlags(); clearWasSignedIn();
        autoReconnectLatchRef.current.clear(); setMfaNagUrl(null);
        queryClient.clear(); setDesktopHandoff(null); setAuthNotice(sessionExpiredMessage({ code: failure.code, message: failure.message }));
        navigate('/', { replace: true });
      } else if (failure instanceof DOMException && failure.name === 'AbortError') {
        setLogoutError('Sign out took too long. Check the connection and try again.');
      } else setLogoutError(failure instanceof ApiError
        ? `Sign out failed (HTTP ${failure.status}). Refresh the page and retry.`
        : 'Sign out could not be confirmed. Check the connection and retry.');
    } finally {
      logoutLock.current = false;
      setLogoutPending(false);
    }
  }

  const isPublicAuthRoute = ['/activate-invitation', '/forgot-password', '/reset-password'].includes(location.pathname);

  if (isPublicAuthRoute || authNotice || (userQuery.isError && userQuery.error instanceof ApiError && userQuery.error.status === 401)) {
    // Fresh load with a dead session: only nag when this tab had
    // actually signed in (sessionStorage marker); a first visit gets a
    // plain login form. session_replaced gets its exact explanation.
    const freshLoadNotice = !authNotice && userQuery.isError
      && userQuery.error instanceof ApiError && userQuery.error.status === 401 && wasSignedIn()
      ? sessionExpiredMessage({ code: userQuery.error.code, message: userQuery.error.message })
      : undefined;
    return <div className="auth-app" style={style}><PublicAuthentication onAuthenticated={completeAuthentication}
      expiredMessage={!isPublicAuthRoute ? (authNotice || freshLoadNotice) : undefined} shutdownUrl={desktopShutdownUrl} /></div>;
  }
  if (userQuery.isPending && !user) return <div className="app-loading" style={style}>Checking your secure session…</div>;
  if (userQuery.isError && (!user || (userQuery.error instanceof ApiError && (userQuery.error.status === 401 || userQuery.error.status === 403)))) {
    return <div className="app-loading" style={style}><div><p className="form-error" role="alert">Unable to verify your session. No dashboard data was opened.</p><button onClick={() => void userQuery.refetch()}>Retry</button></div></div>;
  }
  if (!user) return <div className="app-loading" style={style}><p className="form-error" role="alert">No authenticated user was returned.</p></div>;

  if (user.initial_setup_required) return <div className="auth-app" style={style}><DesktopInstallerFallback userId={user.id} description="Your account is signed in. Download the desktop companion now; activity tracking remains unavailable until your account and device are authorized." /><Suspense fallback={<div className="app-loading" style={style}>Loading secure organization setup…</div>}>
    <ErrorBoundary label="Organization setup"><InitialOrganizationSetup employee={{ id: user.employee?.id ?? 0, name: user.name }} onSetupComplete={() => window.location.replace('/')} /></ErrorBoundary>
    <button className="signout-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>
    {logoutError && <p className="inline-error" role="alert">{logoutError}</p>}
  </Suspense></div>;

  if (!role) return <div className="auth-app" style={style}><WorkspaceSelection user={user} busy={changeWorkspace.isPending} onSelect={(id) => changeWorkspace.mutate(id)} />
    {(switchError || logoutError) && <p className="form-error" role="alert">{switchError || logoutError}</p>}<button className="text-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button></div>;

  if (!hasUserOnboardingStage && onboardingQuery.isPending && !onboardingQuery.data) return <div className="app-loading" style={style}>Verifying onboarding and account eligibility…</div>;
  if (!hasUserOnboardingStage && onboardingQuery.isError && (!onboardingQuery.data || (onboardingQuery.error instanceof ApiError && (onboardingQuery.error.status === 401 || onboardingQuery.error.status === 403)))) return <div className="auth-app" style={style}><AuthPanel title="Access is restricted" description="The server could not verify your onboarding status. Regular workspace data remains closed.">
    <button className="primary-button" onClick={() => void onboardingQuery.refetch()}>Retry verification</button><button className="text-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>{logoutError && <p className="inline-error" role="alert">{logoutError}</p>}
  </AuthPanel></div>;
  if (!onboardingAllowed) return <div className="auth-app onboarding-shell" style={style}>
    <DesktopInstallerFallback userId={user.id} desktopConnected={desktopOnline} description="Download EEV Workforce Desktop. Attendance and tracked work require an active paired companion with a fresh heartbeat." />
    <header className="onboarding-topbar">
      <span className="onboarding-topbar-brand">EEV Workforce Portal</span>
      <button className="secondary-button signout-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>
    </header>
    {logoutError && <p className="inline-error" role="alert">{logoutError}</p>}
    <ErrorBoundary label="Onboarding"><OnboardingWorkflow role={role} employeeId={user.employee?.id ?? null} mode="candidate" /></ErrorBoundary>
  </div>;

  if (accessQuery.isError && (!accessQuery.data || (accessQuery.error instanceof ApiError && (accessQuery.error.status === 401 || accessQuery.error.status === 403)))) {
    if (accessQuery.error instanceof ApiError && accessQuery.error.code === 'employment_not_started') {
      return <div className="auth-app" style={style}><AuthPanel title="Your joining date has not started" description="The server has not enabled regular workspace access yet. No client-side setting can change this date.">
        <button className="primary-button" onClick={() => void accessQuery.refetch()}>Check eligibility again</button><button className="text-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>{logoutError && <p className="inline-error" role="alert">{logoutError}</p>}
      </AuthPanel></div>;
    }
    if (accessQuery.error instanceof ApiError && accessQuery.error.code === 'onboarding_required') {
      return <div className="auth-app" style={style}><OnboardingWorkflow role={role} employeeId={user.employee?.id ?? null} mode="candidate" /><button className="text-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>{logoutError && <p className="inline-error" role="alert">{logoutError}</p>}</div>;
    }
    return <div className="auth-app" style={style}><AuthPanel title="Access is restricted" description="The server could not verify this workspace. Dashboard data remains closed.">
      <p className="form-error" role="alert">{accessQuery.error instanceof ApiError && accessQuery.error.status === 403 ? 'This account or workspace is not eligible.' : 'The secure access check failed.'}</p>
      <button className="primary-button" onClick={() => void accessQuery.refetch()}>Retry verification</button><button className="text-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>{logoutError && <p className="inline-error" role="alert">{logoutError}</p>}
    </AuthPanel></div>;
  }

  const unreadCount = Number(accessQuery.data?.data.unread ?? 0);
  const filteredNavItems = searchTerm.trim()
    ? items.filter((item) => item.label.toLowerCase().includes(searchTerm.trim().toLowerCase()))
    : [];
  const desktopStatusLabel = desktopReadinessQuery.isPending
    ? 'Checking…'
    : connectedToDifferentDevice
      ? 'Different device connected'
      : desktopOnline
      ? (livePresenceDevice?.work_state === 'system_active'
        ? `Connected · Active${livePresenceDevice.today_productivity_percent != null ? ` (${livePresenceDevice.today_productivity_percent}% input)` : ''}`
        : livePresenceDevice?.work_state === 'system_idle' ? 'Connected · Idle' : 'Connected')
      : desktopReadiness.reason === 'heartbeat_stale' || readinessData?.state === 'stale'
        ? 'Heartbeat stale'
        : desktopReadiness.reason === 'stale_data'
          ? 'Status stale — refreshing'
          : desktopReadiness.reason === 'status_error'
            ? 'Status unavailable'
            : readinessData?.state === 'not_connected' || readinessData?.state === 'expired_link'
              ? 'Start companion'
              : readinessData?.state === 'not_registered' || readinessData?.state === 'not_paired'
                ? 'Not paired'
                : 'Unavailable';

  return <div className={`app-shell shell role-${role.toLowerCase().replace(' ', '-')} ${flatDark ? 'flat' : ''}`} style={style}>
    {showDesktopOnboarding && <DesktopOnboardingWizard downloadUrl={desktopDownloadUrl} hasPairedDevice={activeDesktopDevices.length > 0} abandoned={desktopAbandoned} userId={user.id} connected={desktopOnline} onRequestDownload={() => requestFirstDesktopInstallerDownload(user.id)} onClose={() => setDesktopOnboardingDismissed(true)} onConnect={() => void desktopConnect.connect()} connectStatus={desktopConnect.status} connectError={desktopConnect.error} connectLaunchUrl={desktopConnect.launchUrl} />}
    <button className="mobile-menu" aria-label="Open navigation" aria-expanded={menuOpen} onClick={() => setMenuOpen(!menuOpen)}>☰</button>
    <aside className={`sidebar g ${menuOpen ? 'open' : ''}`}>
      <div className="brand bn">
        <span className="brand-mark brand-logo"><EevLogo /></span>
        <span><strong>EEV</strong><small>Workforce Management Portal</small></span>
      </div>
      <div className="workspace-card">
        <span className="workspace-card-icon" aria-hidden="true"><PortalIcon name="users" size={18} /></span>
        <span className="workspace-card-copy"><strong>{workspace?.name ?? role}</strong><small>{user.employee?.department ?? user.employee?.designation ?? user.employee?.employee_number ?? 'Active workspace'}</small></span>
        {canSwitchWorkspace(user.workspaces) && <>
          <select aria-label="Switch active workspace" value={workspace?.id ?? ''} disabled={changeWorkspace.isPending}
            onChange={(event) => {
              const id = Number(event.target.value);
              if (Number.isFinite(id) && id > 0 && id !== workspace?.id) changeWorkspace.mutate(id);
            }}>
            {user.workspaces.map((choice) => <option key={choice.id} value={choice.id}>{choice.name}</option>)}
          </select>
          <span className="workspace-card-chevron" aria-hidden="true">▾</span>
        </>}
      </div>
      <nav aria-label="Main navigation">
        {items.map((item, idx) => {
          const showGroup = item.group && (idx === 0 || items[idx - 1]?.group !== item.group);
          return (
            <div key={item.path}>
              {showGroup && <div className="sidebar-caption">{item.group}</div>}
              <NavLink
                to={item.path}
                end={item.path === '/'}
                onClick={() => setMenuOpen(false)}
                className={({ isActive }) => `nav-item ${isActive ? 'active' : ''}`}
              >
                <span className="nav-icon" aria-hidden="true"><PortalIcon name={item.icon} size={18} /></span>
                <span>{item.label}</span>
                {item.path === '/notifications' && unreadCount > 0 && <em className="nav-badge">{unreadCount}</em>}
              </NavLink>
            </div>
          );
        })}
      </nav>
      {role === 'HR' && (
        <Link className="hs" to="/policies" onClick={() => setMenuOpen(false)}>
          <PortalIcon name="headset" size={18} />
          <span>HR Policies &amp; Help</span>
        </Link>
      )}
      <div className="sidebar-footer" style={role === 'HR' ? { marginTop: 10 } : { marginTop: 'auto' }}>
        <span className="avatar pr">{initialsFromName(user.name)}</span>
        <span style={{ minWidth: 0 }}>
          <strong>{user.name}</strong>
          <small>{user.employee?.employee_number ?? role}</small>
        </span>
      </div>
    </aside>
    <div className="main-column">
      <header className="topbar tb">
        {canSwitchWorkspace(user.workspaces) && (
          <select
            className="rs"
            aria-label="Mobile workspace selector"
            value={workspace?.id ?? ''}
            disabled={changeWorkspace.isPending}
            onChange={(event) => {
              const id = Number(event.target.value);
              if (Number.isFinite(id) && id > 0 && id !== workspace?.id) changeWorkspace.mutate(id);
            }}
          >
            {user.workspaces.map((choice) => (
              <option key={choice.id} value={choice.id}>{choice.name}</option>
            ))}
          </select>
        )}
        {role !== 'Employee' && (
          <span className="tmx">
            <PortalIcon name={role === 'HR' ? 'pin' : role === 'Admin' ? 'shield' : 'users'} size={15} />
            <span>{role === 'HR' ? 'People & Culture' : role === 'Admin' ? 'Organization Control' : `${role} Scope`}</span>
          </span>
        )}
        <div className="se-wrap">
          <label className="se">
            <span aria-hidden="true" style={{ opacity: 0.78 }}>⌕</span>
            <input
              ref={searchInputRef}
              type="search"
              value={searchTerm}
              placeholder="Search pages…"
              aria-label="Search portal"
              onFocus={() => setSearchOpen(true)}
              onBlur={() => window.setTimeout(() => setSearchOpen(false), 180)}
              onChange={(event) => {
                setSearchTerm(event.target.value);
                setSearchOpen(true);
              }}
              onKeyDown={(event) => {
                if (event.key === 'Enter' && filteredNavItems.length > 0) {
                  event.preventDefault();
                  navigate(filteredNavItems[0].path);
                  setSearchTerm('');
                  setSearchOpen(false);
                }
              }}
            />
            <kbd>Ctrl + K</kbd>
          </label>
          {searchOpen && filteredNavItems.length > 0 && (
            <div className="se-results" role="listbox" aria-label="Quick navigation matches">
              {filteredNavItems.slice(0, 8).map((match) => (
                <button
                  key={match.path}
                  type="button"
                  role="option"
                  onMouseDown={(event) => {
                    event.preventDefault();
                    navigate(match.path);
                    setSearchTerm('');
                    setSearchOpen(false);
                  }}
                >
                  <PortalIcon name={match.icon} size={16} />
                  <span>{match.label}</span>
                  <small>{match.path}</small>
                </button>
              ))}
            </div>
          )}
        </div>
        {role === 'Employee' && (
          <>
            <span className="sx">
              <span className="kt2" style={{ width: 28, height: 28 }}><PortalIcon name="mon" size={16} /></span>
              <span>
                Desktop Sync
                <br />
                <b style={{ color: desktopOnline ? '#5ee0a0' : '#f4f8f6' }}>{desktopStatusLabel}</b>
              </span>
            </span>
            <span className="sx">
              <span className="kt2" style={{ width: 28, height: 28 }}><PortalIcon name="pin" size={16} /></span>
              <span>
                Portal Status
                <br />
                <b style={{ color: '#5ee0a0' }}>✔ Verified Session</b>
              </span>
            </span>
          </>
        )}
        <div className="topbar-actions">
          <ColorModeToggle theme={theme} mode={colorMode} onToggle={setColorMode} />
          <button className="ib" type="button" aria-label="Customize theme" title="Customize theme" onClick={() => setThemeOpen(true)}>◐</button>
          <Link className="ib ai" to="/assistant" aria-label="AI Assistant" title="AI Assistant">
            <PortalIcon name="sparkle" size={18} />
          </Link>
          <Link className="ib wh" to="/notifications" aria-label="Notifications" title="Notifications">
            <PortalIcon name="bell" size={18} />
            {unreadCount > 0 ? <span className="ib-badge">{unreadCount > 99 ? '99+' : unreadCount}</span> : null}
          </Link>
          <Link className="pf" to={role === 'Employee' ? '/profile' : '/notifications'}>
            <span className="av pr">{initialsFromName(user.name)}</span>
            <div>
              <b>{user.name}</b>
              <small>{role}</small>
            </div>
          </Link>
          <button className="signout-button" type="button" disabled={logoutPending} aria-busy={logoutPending} onClick={() => void signOut()}>{logoutPending ? 'Signing out…' : 'Sign out'}</button>
        </div>
      </header>
      {(switchError || logoutError) && <p className="inline-error" role="alert">{switchError || logoutError}</p>}
      <main className="content-panel">
        {mfaNagUrl && <MfaEnrolNag enrolUrl={mfaNagUrl} />}
        <DesktopHandoffNotice handoff={desktopHandoff ?? restoredDesktopHandoff} availableDevices={activeDesktopDevices.map((device) => ({ id: device.id, name: `${device.device_name} (Device ${device.id})` }))} canPair={workspace!.permissions.includes('desktop.devices.manage-own')} desktopHeartbeatFresh={desktopHeartbeatFresh} readinessState={desktopReadiness.reason === 'another_device' ? 'another_device_connected' : connectedToDifferentDevice ? 'device_mismatch' : desktopReadiness.reason === 'heartbeat_stale' ? 'stale' : readinessData?.state ?? (desktopReadinessQuery.isPending ? 'checking' : undefined)} handoffError={desktopHandoffError} retryAt={desktopHandoffRetryAt} connectStatus={desktopConnect.status} connectError={desktopConnect.error} connectLaunchUrl={desktopConnect.launchUrl} allowConnectWithoutDevice={desktopAbandoned || desktopReadiness.reason === 'another_device'} preferredDeviceId={preferredDesktopDeviceId} onConnect={handleDesktopConnect} onCancelConnect={desktopConnect.cancel} />
        <ErrorBoundary key={location.pathname} label="This page">
        <Suspense fallback={<p role="status" className="dashboard-empty">Loading workspace page…</p>}>
          <div key={location.pathname} className="anim-page">
          <Routes><Route path="/onboarding" element={role === 'HR' || role === 'Admin'
            ? <RoleWorkspacePage role={role} item={{ label: 'Onboarding review', path: '/onboarding' }} />
            : <OnboardingWorkflow role={role} employeeId={user.employee?.id ?? null} />} />
            <Route path="/" element={<Dashboard user={user} role={role} unread={accessQuery.data?.data.unread} />} />
            {items.filter((item) => item.path !== '/' && item.path !== '/onboarding').map((item) => <Route key={item.path} path={item.path} element={<ResourcePage item={item} role={role} user={user} />} />)}
            <Route path="*" element={<Card title="Page unavailable"><Empty label="This page is not part of the active workspace." /></Card>} /></Routes>
          </div>
        </Suspense>
        </ErrorBoundary>
      </main>
    </div>
    {themeOpen && <div className="modal-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) setThemeOpen(false); }}><div className="theme-dialog" role="dialog" aria-modal="true" aria-labelledby="theme-heading">
      <div className="dialog-top"><div><h2 id="theme-heading">Customize your workspace</h2><p>{backgrounds.length * glass.length} background and glass combinations</p></div><button className="icon-button" aria-label="Close theme selector" onClick={() => setThemeOpen(false)}>×</button></div>
      <h3>Background</h3><div className="theme-options">{backgrounds.map((choice, index) => <button key={choice.name} aria-pressed={theme.background === index}
        onClick={() => setTheme({ ...theme, background: index })}><span className="swatch" style={{ background: `radial-gradient(circle at 80% 80%,${choice.glow},transparent 60%),linear-gradient(135deg,${choice.wash},${choice.base})` }} />{choice.name}</button>)}</div>
      <h3>Glass treatment</h3><div className="theme-options">{glass.map((choice, index) => <button key={choice.name} aria-pressed={theme.glass === index}
        onClick={() => setTheme({ ...theme, glass: index })}><span className="swatch" style={{ background: choice.card }} />{choice.name}</button>)}</div>
    </div></div>}
  </div>;
}
