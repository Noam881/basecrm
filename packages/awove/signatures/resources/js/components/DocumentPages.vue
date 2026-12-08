<script setup lang="ts">
import { t } from "@/lib/i18n";
import { ref } from "vue";
import { localUrl, type DocumentPage } from "../types";
defineProps<{ pages: DocumentPage[] }>();
const failed = ref<number[]>([]);
</script>
<template>
    <div class="signatures-pages">
        <p v-if="!pages.length" class="crm-muted">
            {{ t("Document preview is not available yet.") }}
        </p>
        <figure
            v-for="page in pages"
            :key="page.page"
            class="signatures-page-wrap"
        >
            <figcaption class="crm-muted">
                {{ t("Page {page}", { page: page.page }) }}
            </figcaption>
            <div
                class="signatures-page"
                dir="ltr"
                :style="{ aspectRatio: `${page.width} / ${page.height}` }"
            >
                <img
                    v-if="
                        localUrl(page.image_url) && !failed.includes(page.page)
                    "
                    :src="localUrl(page.image_url)"
                    :alt="t('Document page {page}', { page: page.page })"
                    loading="lazy"
                    @error="failed.push(page.page)"
                />
                <p v-else class="crm-alert" role="alert">
                    {{
                        t(
                            "This page preview could not be loaded. Download the document to review it.",
                        )
                    }}
                </p>
            </div>
        </figure>
    </div>
</template>
<style scoped>
.signatures-pages {
    display: grid;
    gap: var(--crm-space-6);
    min-width: 0;
}
.signatures-page-wrap {
    margin: 0;
    min-width: 0;
}
.signatures-page-wrap figcaption {
    margin-block-end: var(--crm-space-2);
}
.signatures-page {
    position: relative;
    width: 100%;
    max-width: 52rem;
    margin-inline: auto;
    overflow: hidden;
    border: 1px solid var(--md-sys-color-outline-variant);
    background: var(--md-sys-color-surface);
}
.signatures-page img {
    display: block;
    width: 100%;
    height: auto;
}
.signatures-page > p {
    padding: var(--crm-space-6);
}
</style>
