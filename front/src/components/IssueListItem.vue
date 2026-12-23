<!-- SPDX-FileCopyrightText: 2026 DowarDev -->
<!-- SPDX-License-Identifier: AGPL-3.0-only -->

<template>
  <ion-item button @click="navigateToDetail">
    <ion-label>
      <h2>{{ issue.title }}</h2>
      <p>{{ issue.type }}<span v-if="issue.project"> · {{ issue.project.name }}</span></p>
      <p>
        <ion-badge :color="levelColor" class="ion-margin-end">{{ issue.level }}</ion-badge>
        <ion-badge :color="statusColor" class="ion-margin-end">{{ issue.status }}</ion-badge>
        <ion-text color="medium" class="ion-margin-start">
          {{ issue.count }} eventos · {{ issue.users_affected }} usuarios · visto {{ formatDate(issue.last_seen_at) }}
        </ion-text>
      </p>
    </ion-label>
  </ion-item>
</template>

<script setup lang="ts">
import { IonBadge, IonItem, IonLabel, IonText, useIonRouter } from '@ionic/vue';
import { computed } from 'vue';
import type { IssueSummary } from '@/types';

interface Props {
  issue: IssueSummary;
}

const props = defineProps<Props>();
const ionRouter = useIonRouter();

const levelColor = computed(() => {
  switch (props.issue.level) {
    case 'critical':
    case 'error':
      return 'danger';
    case 'warning':
      return 'warning';
    case 'info':
      return 'primary';
    default:
      return 'medium';
  }
});

const statusColor = computed(() => {
  switch (props.issue.status) {
    case 'open':
      return 'danger';
    case 'in_progress':
      return 'warning';
    case 'resolved':
      return 'success';
    case 'archived':
      return 'medium';
    default:
      return 'medium';
  }
});

function formatDate(dateStr: string): string {
  return new Date(dateStr).toLocaleString();
}

function navigateToDetail(): void {
  ionRouter.push(`/issues/${props.issue.id}`);
}
</script>
