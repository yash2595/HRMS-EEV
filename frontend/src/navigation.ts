import type { PortalIconName } from './charts';
import type { Role } from './workspace';

/**
 * One sidebar entry / portal page.
 * `label` is the plain-English page name shown in the sidebar and as the
 * page heading; `description` is the one line under the heading that
 * tells the user what this page is for. Keep both free of jargon —
 * a new joiner should understand them without training.
 */
export type NavItem = { label: string; description: string; path: string; icon: PortalIconName; endpoint?: string; group?: string };

/**
 * The portal route table: sidebar entries and the authenticated
 * <Routes> in App.tsx are both built from this, and
 * RouteSmoke.test.tsx enumerates every role's pages from it, so a
 * page added here is automatically render-smoke-tested. A path that
 * is not listed here falls through to the "Page unavailable" route,
 * which is how removed pages (e.g. the old Automation page) stay
 * unreachable without touching App.tsx or the backend.
 */
export const navigation: Record<Role, NavItem[]> = {
  Employee: [
    { label: 'Dashboard', description: "Your day at a glance: clock-in status, today's work time and pending items.", path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'Attendance', description: 'See your daily attendance and your clock-in and clock-out times.', path: '/attendance', icon: 'cal', group: 'Dashboard' },
    { label: 'Projects', description: 'Projects you are part of and how they are progressing.', path: '/projects', icon: 'layers', group: 'Dashboard' },
    { label: 'Project Tasks', description: 'Tasks inside your projects. Start the timer here while you work on a task.', path: '/tasks', icon: 'task', group: 'Dashboard' },
    { label: 'Work Tasks', description: 'Work assigned to you by anyone, and work you assign to others.', path: '/work-tasks', icon: 'task', group: 'Dashboard' },
    { label: 'Meetings', description: 'Your meetings and calendar invites.', path: '/meetings', icon: 'vid', group: 'Work & Time' },
    { label: 'Leave', description: 'Apply for leave and see how much leave you have left.', path: '/leave', icon: 'plane', group: 'Work & Time' },
    { label: 'Work From Home', description: 'Ask for permission to work from home.', path: '/wfh', icon: 'home', group: 'Work & Time' },
    { label: 'Overtime', description: 'Extra hours you worked beyond office hours and their approval status.', path: '/overtime', icon: 'clock', group: 'Work & Time' },
    { label: 'Idle Time', description: 'Time when your computer was not used. Explain genuine breaks here so they are not counted as idle.', path: '/idle-exceptions', icon: 'clock', group: 'Work & Time' },
    { label: 'Official Duty', description: 'Tell the company when you go out for official work during office hours.', path: '/on-duty', icon: 'brief', group: 'Work & Time' },
    { label: 'Work Summary', description: 'What you worked on each day, saved when you clock out.', path: '/work-summary', icon: 'bars', group: 'Reporting' },
    { label: 'Daily Report (TCR)', description: 'Your daily work report. It becomes part of your monthly report.', path: '/tcr', icon: 'doc', group: 'Reporting' },
    { label: 'Monthly Report (TCR)', description: "Your full month's work report. Submit it at month end for approval.", path: '/tcr-monthly', icon: 'doc', group: 'Reporting' },
    { label: 'Leave Calendar', description: 'Who in the team is on leave, day by day.', path: '/leave-calendar', icon: 'calok', group: 'Reporting' },
    { label: 'Monthly Summary', description: 'Your attendance and work totals for the month, in simple charts.', path: '/monthly-analytics', icon: 'bars', group: 'Reporting' },
    { label: 'Notifications', description: 'All alerts and updates sent to you.', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Policies & Notices', description: 'Company rules and announcements you must read.', path: '/policies', icon: 'book', group: 'Workspace' },
    { label: 'Policy Videos', description: 'Short videos that explain company policies.', path: '/policy-videos', icon: 'vid', group: 'Workspace' },
    { label: 'Company Assets', description: 'Laptop and other company items given to you.', path: '/assets', icon: 'box', group: 'Workspace' },
    { label: 'Salary', description: 'Your salary details and incentive status.', path: '/salary', icon: 'coins', group: 'Workspace' },
    { label: 'Profile', description: 'Your personal and job details.', path: '/profile', icon: 'usr', group: 'Account' },
    { label: 'Security', description: 'Password and extra login safety settings.', path: '/security', icon: 'lock', group: 'Account' },
    { label: 'Devices & Logins', description: 'Computers and browsers where you are logged in. Remove any you do not recognise.', path: '/sessions', icon: 'shield', group: 'Account' },
    { label: 'AI Assistant', description: 'Ask questions and get help inside the portal.', path: '/assistant', icon: 'sparkle', group: 'Account' },
  ],
  'Team Leader': [
    { label: 'Dashboard', description: "Your team's day at a glance: attendance, pending approvals and work.", path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'My Team', description: 'People who report to you and their current status.', path: '/team', icon: 'users', group: 'Dashboard' },
    { label: 'Attendance', description: "Your team's attendance, mismatches and correction requests.", path: '/attendance', icon: 'cal', group: 'Daily Work' },
    { label: 'Project Tasks', description: 'Create and track tasks inside projects for your team.', path: '/tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Work Tasks', description: 'Assign work to anyone and track work assigned to you.', path: '/work-tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Work Summaries', description: 'Daily work updates submitted by your team.', path: '/work-summary', icon: 'bars', group: 'Daily Work' },
    { label: 'Daily Report Review (TCR)', description: "Check and approve your team's daily work reports.", path: '/tcr', icon: 'doc', group: 'Daily Work' },
    { label: 'Monthly Report (TCR)', description: 'Your own monthly work report. Submit it at month end for approval.', path: '/tcr-monthly', icon: 'doc', group: 'Daily Work' },
    { label: 'Monthly Report Review', description: "Review and approve your team's monthly work reports.", path: '/tcr-monthly-review', icon: 'doc', group: 'Daily Work' },
    { label: 'Approvals', description: 'Leave, work-from-home, overtime and other requests waiting for your decision.', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Reviews' },
    { label: 'Idle Time Review', description: 'Idle time reported for your team. Accept genuine breaks or reject them.', path: '/idle-exceptions', icon: 'clock', group: 'Reviews' },
    { label: 'Meetings', description: 'Your meetings and calendar invites.', path: '/meetings', icon: 'vid', group: 'Reviews' },
    { label: 'Performance', description: 'Work performance records of your team.', path: '/performance', icon: 'trend', group: 'Reviews' },
    { label: 'Monthly Summary', description: 'Monthly attendance and work totals in simple charts.', path: '/monthly-analytics', icon: 'bars', group: 'Reviews' },
    { label: 'Compare Team Members', description: "Compare team members' work and attendance side by side.", path: '/team-comparison', icon: 'bars', group: 'Reviews' },
    { label: 'Notifications', description: 'All alerts and updates sent to you.', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Policy Videos', description: 'Short videos that explain company policies.', path: '/policy-videos', icon: 'vid', group: 'Workspace' },
    { label: 'Devices & Logins', description: 'Computers and browsers where you are logged in. Remove any you do not recognise.', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', description: 'Ask questions and get help inside the portal.', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  Manager: [
    { label: 'Dashboard', description: "Your team's day at a glance: attendance, pending approvals and work.", path: '/', icon: 'home', group: 'Dashboard' },
    { label: 'My Team', description: 'People who report to you and their current status.', path: '/team', icon: 'users', group: 'Dashboard' },
    { label: 'Projects', description: 'Company projects, their deadlines and progress.', path: '/projects', icon: 'layers', group: 'Dashboard' },
    { label: 'Project Tasks', description: 'Create and track tasks inside projects for your team.', path: '/tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Work Tasks', description: 'Assign work to anyone and track work assigned to you.', path: '/work-tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Attendance', description: "Your team's attendance, mismatches and correction requests.", path: '/attendance', icon: 'cal', group: 'Daily Work' },
    { label: 'Work Summaries', description: 'Daily work updates submitted by your team.', path: '/work-summary', icon: 'bars', group: 'Daily Work' },
    { label: 'Daily Report Review (TCR)', description: "Check and approve your team's daily work reports.", path: '/tcr', icon: 'doc', group: 'Daily Work' },
    { label: 'Monthly Report (TCR)', description: 'Your own monthly work report. Submit it at month end for approval.', path: '/tcr-monthly', icon: 'doc', group: 'Daily Work' },
    { label: 'Monthly Report Review', description: "Review and approve your team's monthly work reports.", path: '/tcr-monthly-review', icon: 'doc', group: 'Daily Work' },
    { label: 'Finance', description: 'Project money: budget, cost, income and profit.', path: '/finance', icon: 'coins', group: 'Management' },
    { label: 'Approvals', description: 'Leave, work-from-home, overtime and other requests waiting for your decision.', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Management' },
    { label: 'Leave', description: 'Leave requests and leave balances.', path: '/leave', icon: 'umbrella', group: 'Management' },
    { label: 'Work From Home', description: 'Work-from-home requests and their approval status.', path: '/wfh', icon: 'home', group: 'Requests' },
    { label: 'Overtime', description: 'Extra hours worked beyond office hours and their approval status.', path: '/overtime', icon: 'clock', group: 'Requests' },
    { label: 'Official Duty', description: 'Official work outside the office during office hours.', path: '/on-duty', icon: 'brief', group: 'Requests' },
    { label: 'Meetings', description: 'Your meetings and calendar invites.', path: '/meetings', icon: 'vid', group: 'Reports' },
    { label: 'Performance', description: 'Work performance records of your team.', path: '/performance', icon: 'trophy', group: 'Reports' },
    { label: 'Monthly Summary', description: 'Monthly attendance and work totals in simple charts.', path: '/monthly-analytics', icon: 'bars', group: 'Reports' },
    { label: 'Compare Team Members', description: "Compare team members' work and attendance side by side.", path: '/team-comparison', icon: 'bars', group: 'Reports' },
    { label: 'Notifications', description: 'All alerts and updates sent to you.', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Policy Videos', description: 'Short videos that explain company policies.', path: '/policy-videos', icon: 'vid', group: 'Workspace' },
    { label: 'Devices & Logins', description: 'Computers and browsers where you are logged in. Remove any you do not recognise.', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', description: 'Ask questions and get help inside the portal.', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  HR: [
    { label: 'Dashboard', description: 'Company people overview: attendance, new joiners and pending work.', path: '/', icon: 'home', group: 'Overview' },
    { label: 'Employees', description: 'Add new employees and manage all employee records.', path: '/employees', icon: 'users', group: 'People' },
    { label: 'New Joiners', description: 'New employees who are joining: check their documents and joining steps.', path: '/onboarding', icon: 'uadd', group: 'People' },
    { label: 'Directory', description: "Search any employee's contact and job details quickly.", path: '/directory', icon: 'book', group: 'People' },
    { label: 'Attendance & Daily Reports', description: 'Attendance mismatches, corrections and daily work reports.', path: '/attendance', icon: 'cal', group: 'Daily Work' },
    { label: 'Work Tasks', description: 'Assign work to anyone and track work assigned to you.', path: '/work-tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Monthly Report (TCR)', description: 'Your own monthly work report. Submit it at month end for approval.', path: '/tcr-monthly', icon: 'doc', group: 'Daily Work' },
    { label: 'Attendance Matching', description: 'Match fingerprint (biometric) punches with portal attendance and fix differences.', path: '/attendance-reconciliation', icon: 'calok', group: 'Daily Work' },
    { label: 'Leave Management', description: 'All leave requests, leave balances and leave rules.', path: '/leave', icon: 'calok', group: 'Daily Work' },
    { label: 'Performance', description: 'Work performance records of employees.', path: '/performance', icon: 'bars', group: 'Daily Work' },
    { label: 'Salary & Incentives', description: 'Salary records and incentive approvals.', path: '/salary', icon: 'coins', group: 'Daily Work' },
    { label: 'Company Assets', description: 'Laptops and other items given to employees. Assign and track them here.', path: '/assets', icon: 'box', group: 'Daily Work' },
    { label: 'Employee Exit', description: 'Complete the leaving process when an employee resigns or leaves.', path: '/exit', icon: 'exit', group: 'Joining & Leaving' },
    { label: 'Upload Employee List', description: 'Add many employees at once by uploading an Excel file.', path: '/import', icon: 'cloud', group: 'Joining & Leaving' },
    { label: 'Company Policies', description: 'Upload and manage company policy documents.', path: '/policies', icon: 'doc', group: 'Company Rules' },
    { label: 'Policy Videos', description: 'Upload and manage videos that explain company policies.', path: '/policy-videos', icon: 'vid', group: 'Company Rules' },
    { label: 'Notices', description: 'Send announcements to employees.', path: '/notices', icon: 'mega', group: 'Company Rules' },
    { label: 'Reports', description: 'Download attendance, employee and finance reports.', path: '/reports', icon: 'trend', group: 'Company Rules' },
    { label: 'Monthly Summary', description: 'Monthly attendance and work totals in simple charts.', path: '/monthly-analytics', icon: 'bars', group: 'Company Rules' },
    { label: 'Compare Team Members', description: "Compare team members' work and attendance side by side.", path: '/team-comparison', icon: 'bars', group: 'Company Rules' },
    { label: 'Location Permission', description: 'Allow selected employees to log in from outside the office location.', path: '/location-exemptions', icon: 'lock', group: 'Company Rules' },
    { label: 'Holiday Calendar', description: 'Company holidays for the year.', path: '/holiday-calendar', icon: 'doc', group: 'Company Rules' },
    { label: 'Work Hours (Shift)', description: 'Office working hours. Everyone follows the same common shift.', path: '/shifts', icon: 'clock', group: 'Company Rules' },
    { label: 'Notifications', description: 'All alerts and updates sent to you.', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Workspace' },
    { label: 'Profile', description: 'Your personal and job details.', path: '/profile', icon: 'usr', group: 'Workspace' },
    { label: 'Security', description: 'Password and extra login safety settings.', path: '/security', icon: 'lock', group: 'Workspace' },
    { label: 'Devices & Logins', description: 'Computers and browsers where you are logged in. Remove any you do not recognise.', path: '/sessions', icon: 'shield', group: 'Workspace' },
    { label: 'AI Assistant', description: 'Ask questions and get help inside the portal.', path: '/assistant', icon: 'sparkle', group: 'Workspace' },
  ],
  Admin: [
    { label: 'Dashboard', description: 'Whole company at a glance: people, attendance and pending approvals.', path: '/', icon: 'home', group: 'Overview' },
    { label: 'Employees', description: 'Add new employees and manage all employee records.', path: '/employees', icon: 'users', group: 'People' },
    { label: 'New Joiner Review', description: "Check and approve new employees' joining documents.", path: '/onboarding', icon: 'uadd', group: 'People' },
    { label: 'Departments & Teams', description: 'Departments, designations, teams and who reports to whom.', path: '/organization', icon: 'layers', group: 'People' },
    { label: 'Projects', description: 'All company projects, their deadlines and progress.', path: '/projects', icon: 'layers', group: 'Daily Work' },
    { label: 'Project Tasks', description: 'Create and track tasks inside projects.', path: '/tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Work Tasks', description: 'Assign work to anyone and track work assigned to you.', path: '/work-tasks', icon: 'task', group: 'Daily Work' },
    { label: 'Monthly Report (TCR)', description: 'Your own monthly work report. Submit it at month end for approval.', path: '/tcr-monthly', icon: 'doc', group: 'Daily Work' },
    { label: 'Monthly Report Review', description: "Review and approve employees' monthly work reports.", path: '/tcr-monthly-review', icon: 'doc', group: 'Daily Work' },
    { label: 'Attendance', description: 'Company attendance records, mismatches and corrections.', path: '/attendance', icon: 'cal', endpoint: '/api/v1/attendance/admin/records', group: 'Daily Work' },
    { label: 'Idle Time Review', description: 'Idle time reported across the company. Accept genuine breaks or reject them.', path: '/idle-exceptions', icon: 'clock', group: 'Daily Work' },
    { label: 'Finance', description: 'Project money: budget, cost, income and profit.', path: '/finance', icon: 'coins', group: 'Daily Work' },
    { label: 'Approvals', description: 'Leave, work-from-home, overtime and other requests waiting for a decision.', path: '/approvals', icon: 'ok', endpoint: '/api/v1/approvals', group: 'Daily Work' },
    { label: 'Leave Management', description: 'All leave requests, leave balances and leave rules.', path: '/leave', icon: 'calok', group: 'Daily Work' },
    { label: 'Performance', description: 'Work performance records of employees.', path: '/performance', icon: 'trend', group: 'Daily Work' },
    { label: 'Company Assets', description: 'Laptops and other items given to employees. Assign and track them here.', path: '/assets', icon: 'box', group: 'Daily Work' },
    { label: 'Office Locations', description: 'Office addresses and the allowed login area around each office.', path: '/offices', icon: 'building', group: 'Office Setup' },
    { label: 'Devices', description: 'Fingerprint machines and employee computers connected to the portal.', path: '/devices', icon: 'mon', group: 'Office Setup' },
    { label: 'Work Hours (Shift)', description: 'Office working hours. Everyone follows the same common shift.', path: '/shifts', icon: 'clock', group: 'Office Setup' },
    { label: 'Attendance Matching', description: 'Match fingerprint (biometric) punches with portal attendance and fix differences.', path: '/attendance-reconciliation', icon: 'calok', group: 'Office Setup' },
    { label: 'User Access', description: 'See which pages and actions each role can use.', path: '/permissions', icon: 'shield', group: 'Company Rules' },
    { label: 'Company Policies', description: 'Company policy documents and joining content employees must read.', path: '/policies', icon: 'vid', group: 'Company Rules' },
    { label: 'Policy Videos', description: 'Upload and manage videos that explain company policies.', path: '/policy-videos', icon: 'vid', group: 'Company Rules' },
    { label: 'Policy Settings', description: 'Company rules like the idle time limit, leave and login settings.', path: '/policy-settings', icon: 'doc', group: 'Company Rules' },
    { label: 'Holiday Calendar', description: 'Company holidays for the year.', path: '/holiday-calendar', icon: 'doc', group: 'Company Rules' },
    { label: 'Reports', description: 'Download attendance, employee and finance reports.', path: '/reports', icon: 'bars', group: 'Reports' },
    { label: 'Monthly Summary', description: 'Monthly attendance and work totals in simple charts.', path: '/monthly-analytics', icon: 'bars', group: 'Reports' },
    { label: 'Compare Team Members', description: "Compare team members' work and attendance side by side.", path: '/team-comparison', icon: 'bars', group: 'Reports' },
    { label: 'Settings', description: 'Main company settings: office hours, reminder timings and system options.', path: '/settings', icon: 'gear', group: 'Admin Settings' },
    { label: 'Location Permission', description: 'Allow selected employees to log in from outside the office location.', path: '/location-exemptions', icon: 'lock', group: 'Admin Settings' },
    { label: 'Upload Employee List', description: 'Add many employees at once by uploading an Excel file.', path: '/import', icon: 'cloud', group: 'Admin Settings' },
    { label: 'Profile', description: 'Your personal and job details.', path: '/profile', icon: 'usr', group: 'Admin Settings' },
    { label: 'Security', description: 'Password and extra login safety settings.', path: '/security', icon: 'lock', group: 'Admin Settings' },
    { label: 'Notifications', description: 'All alerts and updates sent to you.', path: '/notifications', icon: 'bell', endpoint: '/api/v1/notifications', group: 'Admin Settings' },
    { label: 'Devices & Logins', description: 'Computers and browsers where you are logged in. Remove any you do not recognise.', path: '/sessions', icon: 'shield', group: 'Admin Settings' },
    { label: 'AI Assistant', description: 'Ask questions and get help inside the portal.', path: '/assistant', icon: 'sparkle', group: 'Admin Settings' },
  ],
};

/**
 * Look up the sidebar entry (plain label + one-line description) for a
 * role and path. Page headers use this so the heading and the
 * "what is this page for" line always match the sidebar, even when a
 * route is registered with only a label and path.
 */
export function navItemForPath(role: Role, path: string): NavItem | undefined {
  return navigation[role].find((item) => item.path === path);
}
