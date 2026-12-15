import { Component, Input } from '@angular/core';
import { takeUntil } from 'rxjs';
import { BaseAtomicComponent } from '../BaseAtomicComponent.class';
import { ObjectBase } from '../../objectBase.interface';

/**
 * A DATETIME field. The API gives an atom as ISO-8601 text with an offset (2026-12-21T11:45:30+01:00);
 * the calendar works with a Date, shown in the browser's time zone, with hours, minutes and seconds.
 * A changed value goes back as an instant in UTC, so the backend never has to guess its zone (prototype#602).
 */
@Component({
  selector: 'app-atomic-datetime',
  templateUrl: './atomic-datetime.component.html',
  styleUrls: ['./atomic-datetime.component.css'],
})
export class AtomicDatetimeComponent<I extends ObjectBase | ObjectBase[]> extends BaseAtomicComponent<string, I> {
  // Possible formats can be found at https://www.primefaces.org/primeng/calendar.
  // Scroll down to DateFormat for the documentation. The time follows the date, as HH:mm:ss.
  @Input() format = 'yy-mm-dd';

  /** The value being composed in the field for a new value of a non-UNI relation. */
  newDate: Date | null = null;

  // The Date of the atom's text, kept as long as the text is the same, so the calendar is not reset
  // by every change detection.
  private shownText: string | null = null;
  private shownDate: Date | null = null;

  get dateValue(): Date | null {
    const text = (this.resource?.[this.propertyName] as string | null | undefined) ?? null;
    if (text !== this.shownText) {
      this.shownText = text;
      this.shownDate = text ? new Date(text) : null;
    }
    return this.shownDate;
  }

  set dateValue(date: Date | null) {
    const text = date ? toAtom(date) : null;
    this.shownText = text;
    this.shownDate = date;
    this.resource[this.propertyName] = text as any;
    this.dirty = true;
  }

  /** Adds the composed value once its panel closes, so the time chosen after the day is included. */
  public addDate() {
    if (!this.newDate) return;

    this.interfaceComponent
      .patch(this.resource._path_, [{ op: 'add', path: this.propertyName, value: toAtom(this.newDate) }])
      .pipe(takeUntil(this.destroy$))
      .subscribe((x) => {
        if (x.isCommitted && x.invariantRulesHold) {
          this.newDate = null;
        }
      });
  }
}

/** An instant in UTC, to whole seconds: 2026-12-21T10:45:30Z. */
function toAtom(date: Date): string {
  return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
}
