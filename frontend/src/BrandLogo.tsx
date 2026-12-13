import { useId } from 'react';

export function EevLogo() {
  const gradientId = useId();
  return (
    <svg
      viewBox="0 0 40 40"
      width="40"
      height="40"
      fill="none"
      stroke={`url(#${gradientId})`}
      strokeWidth="3.2"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
    >
      <defs>
        <linearGradient id={gradientId} x1="0" y1="1" x2="1" y2="0">
          <stop offset="0" stopColor="#2ee6c8" />
          <stop offset="1" stopColor="#7be37a" />
        </linearGradient>
      </defs>
      <path d="M6 30c4 2 12 2 18-4 5-5 7-11 10-16-9 0-17 2-22 8-3 3-4 7-6 12zM12 24c5-1 10-4 14-10" />
    </svg>
  );
}
