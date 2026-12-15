<script setup lang="ts">
import { t } from "@/lib/i18n";
import { Link } from "@inertiajs/vue3";
import { allowed, type Capabilities } from "../types";
defineProps<{ active?: string; can: Capabilities }>();
</script>
<template>
    <nav class="crm-tabs" :aria-label="t('Signatures')">
        <Link
            href="/signatures"
            :aria-current="active === 'requests' ? 'page' : undefined"
            >{{ t("Requests") }}</Link
        >
        <Link
            href="/signatures/templates"
            :aria-current="active === 'templates' ? 'page' : undefined"
            >{{ t("Templates") }}</Link
        >
        <Link
            v-if="allowed(can, 'prepare')"
            href="/signatures/prepare"
            :aria-current="active === 'prepare' ? 'page' : undefined"
            >{{ t("Prepare document") }}</Link
        >
    </nav>
</template>
