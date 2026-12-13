import { useState } from 'react';

type Props = { code: string };

export function InvitationActivationCode({ code }: Props) {
  const [copyStatus, setCopyStatus] = useState<'idle' | 'copied' | 'error'>('idle');

  async function copyCode() {
    try {
      await navigator.clipboard.writeText(code);
      setCopyStatus('copied');
    } catch {
      setCopyStatus('error');
    }
  }

  return <section className="invitation-code-card" aria-label="One-time employee activation code">
    <div>
      <h4>One-time activation code</h4>
      <p>Treat this like a password: anyone with the code can activate this employee’s account. Copy it now; it stays only in this page’s memory and clears when you leave or reload.</p>
    </div>
    <div className="invitation-code-line">
      <code aria-label="Activation code">{code}</code>
      <button className="secondary-button" type="button" onClick={() => void copyCode()} aria-label="Copy one-time activation code">Copy code</button>
    </div>
    {copyStatus === 'copied' && <p className="invitation-copy-status success-notice" role="status">Activation code copied.</p>}
    {copyStatus === 'error' && <p className="invitation-copy-status status error" role="status">Copy was unavailable. Select the code above and copy it manually.</p>}
  </section>;
}
