// The component imports Angular libraries that are compiled when they are loaded.
import '@angular/compiler';
import { Subject } from 'rxjs';
import { MenuItem } from 'primeng/api';
import { AppMenuComponent } from './app.menu.component';
import { Navbar } from '../shared/interfacing/navbar.interface';

describe('AppMenuComponent', () => {
  /** The navbar of a prototype with one menu root, two screens and one 'New' button. */
  const navbar = {
    productionEnv: false,
    navs: [
      {
        id: 'MainMenu',
        label: 'Main menu',
        parent: null,
        ifc: null,
        url: null,
        seqNr: null,
      },
      {
        id: 'Claims',
        label: 'Claims',
        parent: 'MainMenu',
        ifc: 'Claims',
        url: null,
        seqNr: 1,
      },
      {
        id: 'Issues',
        label: 'Issues',
        parent: 'MainMenu',
        ifc: 'Issues',
        url: null,
        seqNr: 2,
      },
    ],
    new: [
      {
        label: 'Claim',
        ifcs: [
          { id: 'Claim', label: 'Claim', link: '', resourceType: 'Claim' },
        ],
      },
    ],
  } as unknown as Navbar;

  let refresh: Subject<unknown>;
  let pending: Subject<Navbar>[];
  let errorHandler: { handleError: jest.Mock };

  /** A menu whose navbar requests stay open until the test answers them. */
  function menu(): AppMenuComponent {
    const menuService = {
      refreshSource$: refresh.asObservable(),
      adminMode: false,
      getNavbar: () => {
        const answer = new Subject<Navbar>();
        pending.push(answer);
        return answer.asObservable();
      },
    };
    const layoutService = { isHorizontal: () => false, config: {} };
    return new AppMenuComponent(
      layoutService as any,
      menuService as any,
      { nativeElement: document.createElement('div') } as any,
      { run: (f: () => void) => f() } as any,
      { Claims: '/claims', Issues: '/issues', Claim: '/claim' },
      errorHandler as any,
    );
  }

  /** Answers every open navbar request, the newest first, as a slow server may. */
  function answerNewestFirst(answerWith: Navbar = navbar) {
    [...pending].reverse().forEach((answer) => {
      answer.next(answerWith);
      answer.complete();
    });
    pending = [];
  }

  const labels = (items: MenuItem[]) => items.map((item) => item.label);

  beforeEach(() => {
    sessionStorage.clear();
    refresh = new Subject();
    pending = [];
    errorHandler = { handleError: jest.fn() };
  });

  it('shows the menu root once after one load', () => {
    const component = menu();
    component.ngOnInit();
    answerNewestFirst();
    expect(labels(component.model)).toEqual(['New', 'Main menu']);
    expect(labels(component.model[1].items ?? [])).toEqual([
      'Claims',
      'Issues',
    ]);
  });

  // A front-end of a system (FRONTEND in Ampersand 6) has the interfaces of its roles only,
  // while its back-end lists every interface of the session's roles (OK-37).
  it('leaves out the interfaces and New buttons that this front-end has no route for', () => {
    const wider = {
      ...navbar,
      navs: [
        ...navbar.navs,
        {
          id: 'Census',
          label: 'Census',
          parent: 'MainMenu',
          ifc: 'Census',
          url: null,
          seqNr: 3,
        },
      ],
      new: [
        ...(navbar.new ?? []),
        {
          label: 'Count',
          ifcs: [
            { id: 'Count', label: 'Count', link: '', resourceType: 'Count' },
          ],
        },
      ],
    } as unknown as Navbar;
    const component = menu();
    component.ngOnInit();
    pending.forEach((answer) => {
      answer.next(wider);
      answer.complete();
    });
    expect(labels(component.model[1].items ?? [])).toEqual([
      'Claims',
      'Issues',
    ]);
    expect(labels(component.model[0].items ?? [])).toEqual(['Claim']);
  });

  it('shows the menu root and the New section once after refreshes that overlap', () => {
    const component = menu();
    component.ngOnInit();
    refresh.next(true);
    refresh.next(true);
    answerNewestFirst();
    expect(labels(component.model)).toEqual(['New', 'Main menu']);
  });

  it('builds the menu on the next refresh after a navbar request failed', () => {
    const component = menu();
    component.ngOnInit();
    // The session expired, so the backend refused the first request.
    pending.shift()?.error(new Error('401 Unauthorized'));
    expect(errorHandler.handleError).toHaveBeenCalledTimes(1);
    refresh.next(true);
    answerNewestFirst();
    expect(labels(component.model)).toEqual(['New', 'Main menu']);
  });

  // A rollout renamed a menu item; the tab was open before it and is reloaded after it.
  it('shows the menu of the new version after one reload', () => {
    const first = menu();
    first.ngOnInit();
    answerNewestFirst();
    first.ngOnDestroy();

    const rolledOut = {
      ...navbar,
      navs: navbar.navs.map((nav) =>
        nav.id === 'Issues' ? { ...nav, label: 'Design issues' } : nav,
      ),
    } as Navbar;
    const reloaded = menu();
    reloaded.ngOnInit();
    answerNewestFirst(rolledOut);
    expect(labels(reloaded.model)).toEqual(['New', 'Main menu']);
    expect(labels(reloaded.model[1].items ?? [])).toEqual([
      'Claims',
      'Design issues',
    ]);
  });

  // A tab that ran the previous version of the framework still has its copy of the menu.
  it('ignores a menu that an earlier version left in session storage', () => {
    sessionStorage.setItem(
      'menuItems',
      JSON.stringify([{ label: 'Main menu', items: [{ label: 'Retired' }] }]),
    );
    const component = menu();
    component.ngOnInit();
    answerNewestFirst();
    expect(labels(component.model[1].items ?? [])).toEqual([
      'Claims',
      'Issues',
    ]);
  });
});
