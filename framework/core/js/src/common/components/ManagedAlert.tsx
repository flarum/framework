import type Mithril from 'mithril';
import Component, { type ComponentAttrs } from '../Component';
import Alert from './Alert';
import type { AlertState } from '../states/AlertManagerState';

export interface IManagedAlertAttrs extends ComponentAttrs {
  alert: AlertState;
  onclose: () => void;
}

type AlertEvent = Event & { redraw?: boolean };

/**
 * One alert in the `AlertManager`: announces it to screen readers, and closes
 * it once its time is up.
 */
export default class ManagedAlert<CustomAttrs extends IManagedAlertAttrs = IManagedAlertAttrs> extends Component<CustomAttrs> {
  protected static readonly DEFAULT_DURATION = 10000;

  /** So that an alert doesn't vanish just as the mouse leaves it. */
  protected static readonly MIN_REMAINING = 2000;

  protected timeout: ReturnType<typeof setTimeout> | null = null;
  protected startedAt: number = 0;

  /** How much of its time the alert has left, or `false` when it has no limit. */
  protected remaining: number | false = false;

  protected hovered: boolean = false;
  protected focused: boolean = false;

  protected readonly onvisibilitychange = () => this.updateTimer();

  view() {
    const { componentClass: AlertComponent, attrs, children } = this.attrs.alert;
    const { dismissAfter, ...alertAttrs } = attrs;

    return (
      <div
        className="AlertManager-alert"
        role="alert"
        aria-live={attrs.type === 'error' ? 'assertive' : 'polite'}
        onpointerenter={this.onpointerenter.bind(this)}
        onpointerleave={this.onpointerleave.bind(this)}
        onfocusin={this.onfocusin.bind(this)}
        onfocusout={this.onfocusout.bind(this)}
      >
        <AlertComponent {...alertAttrs} ondismiss={this.dismiss.bind(this)}>
          {children}
        </AlertComponent>
      </div>
    );
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    this.remaining = this.dismissAfter();
    this.updateTimer();

    document.addEventListener('visibilitychange', this.onvisibilitychange);
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    this.stopTimer();

    document.removeEventListener('visibilitychange', this.onvisibilitychange);
  }

  protected dismissAfter(): number | false {
    const { componentClass, attrs } = this.attrs.alert;

    if (attrs.dismissAfter !== undefined) return attrs.dismissAfter;

    const hasControls = [attrs.controls].flat().some(Boolean);

    // A custom component may draw controls that can't be seen from here.
    const isPlainConfirmation = componentClass === Alert && attrs.type === 'success' && attrs.dismissible !== false && !hasControls;

    return isPlainConfirmation ? ManagedAlert.DEFAULT_DURATION : false;
  }

  /** Only for the user closing the alert: a caller may take it as them declining. */
  protected dismiss(...args: unknown[]): void {
    this.attrs.alert.attrs.ondismiss?.(...args);

    this.attrs.onclose();
  }

  // None of these change what is drawn, so they opt out of Mithril's redraw.

  protected onpointerenter(e: AlertEvent): void {
    e.redraw = false;
    this.hovered = true;
    this.updateTimer();
  }

  protected onpointerleave(e: AlertEvent): void {
    e.redraw = false;
    this.hovered = false;
    this.updateTimer();
  }

  protected onfocusin(e: AlertEvent): void {
    e.redraw = false;
    // A click or tap focuses too, but doesn't mean the alert is still in use.
    this.focused = (e.target as HTMLElement).matches(':focus-visible');
    this.updateTimer();
  }

  protected onfocusout(e: AlertEvent): void {
    e.redraw = false;
    this.focused = false;
    this.updateTimer();
  }

  protected isPaused(): boolean {
    return this.hovered || this.focused || document.hidden;
  }

  protected updateTimer(): void {
    const run = this.remaining !== false && !this.isPaused();

    if (run === (this.timeout !== null)) return;

    if (run) {
      this.startedAt = Date.now();
      this.timeout = setTimeout(() => this.attrs.onclose(), this.remaining as number);
    } else {
      this.stopTimer();

      const left = (this.remaining as number) - (Date.now() - this.startedAt);
      this.remaining = Math.max(left, Math.min(this.remaining as number, ManagedAlert.MIN_REMAINING));
    }
  }

  protected stopTimer(): void {
    if (this.timeout !== null) clearTimeout(this.timeout);

    this.timeout = null;
  }
}
