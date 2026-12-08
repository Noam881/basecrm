<script setup lang="ts">
import { t } from "@/lib/i18n";
defineProps<{ errors: Record<string, string | undefined> }>();
</script>
<template>
    <div
        v-if="Object.values(errors).some(Boolean)"
        class="crm-alert"
        role="alert"
    >
        <p>{{ t("Check the highlighted details.") }}</p>
        <ul>
            <li v-for="(message, key) in errors" :key="key">
                {{ t(message) }}
            </li>
        </ul>
    </div>
</template>
