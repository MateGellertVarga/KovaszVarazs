import { Component, OnInit } from '@angular/core';
import { NavbarComponent } from '../navbar/navbar.component';
import { Router, RouterLink } from '@angular/router';
import { AuthService } from '../../services/auth.service';
import { AnnouncementsComponent } from '../announcements/announcements.component';

@Component({
  selector: 'app-home-page',
  imports: [NavbarComponent, RouterLink, AnnouncementsComponent],
  templateUrl: './home-page.component.html',
  styleUrl: './home-page.component.css',
})
export class HomePageComponent {
  constructor(public authService: AuthService) {}
}
