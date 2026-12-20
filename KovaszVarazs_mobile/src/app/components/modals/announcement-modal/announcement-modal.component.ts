import { Component, EventEmitter, Input, OnInit, Output } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { DataService } from 'src/app/services/data.service';
import { ModalNavbarService } from 'src/app/services/modal-navbar.service';
import { AnnouncementModel } from 'src/models/announcementModel';

@Component({
  selector: 'app-announcement-modal',
  templateUrl: './announcement-modal.component.html',
  imports: [FormsModule],
})
export class AnnouncementModalComponent implements OnInit {
  @Input() announcement: AnnouncementModel | null = null;
  @Output() canceled = new EventEmitter<void>();
  @Output() saved = new EventEmitter<AnnouncementModel>();

  constructor(
    private dataService: DataService,
    private modalNavbarService: ModalNavbarService
  ) {}

  scrollY: number = 0;
  viewportHeight: number = 0;
  errorMessage: string = '';
  isSaving: boolean = false;

  ngOnInit() {
    this.scrollY = window.scrollY || window.pageYOffset;
    this.viewportHeight = window.innerHeight;
  }

  scrollIntoView(event: FocusEvent) {
    const target = event.target as HTMLElement;
    if (target) {
      setTimeout(() => {
        target.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }, 100);
    }
  }

  cancel() {
    this.modalNavbarService.closeModal();
    this.canceled.emit();
  }

  save() {
    const a = this.announcement;
    if (!a || this.isSaving || !this.checkRequiredFields(a)) return;

    this.isSaving = true;
    const request =
      a.id != 0
        ? this.dataService.updateAnnouncement(a.id, a)
        : this.dataService.addAnnouncement(a);
    request.subscribe({
      next: (saved: AnnouncementModel) => {
        this.isSaving = false;
        this.saved.emit(saved);
        this.modalNavbarService.closeModal();
      },
      error: (error: any) => {
        this.isSaving = false;
        const errors = error.error?.errors;
        this.errorMessage = errors
          ? ([] as string[]).concat(...(Object.values(errors) as string[][])).join('\n')
          : (error.error?.message ?? error.message);
      },
    });
  }

  private checkRequiredFields(a: AnnouncementModel): boolean {
    const errors: string[] = [];
    if (!a.message?.trim()) errors.push('A közlemény szövege kötelező!');
    if (!a.starts_on) errors.push('A kezdő dátum kötelező!');
    if (!a.ends_on) errors.push('A záró dátum kötelező!');
    if (a.starts_on && a.ends_on && a.ends_on < a.starts_on) {
      errors.push('A záró dátum nem lehet a kezdő dátum előtt!');
    }
    this.errorMessage = errors.join('\n');
    return errors.length === 0;
  }
}
