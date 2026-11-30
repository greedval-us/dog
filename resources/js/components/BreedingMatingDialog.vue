<script setup lang="ts">
import { Heart } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/composables/useI18n';

defineProps<{
    timing: string;
    price: number;
    actionReason: string | null;
    processing: boolean;
    errors: string[];
}>();
const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{ confirm: [] }>();
const { t, number } = useI18n();
</script>

<template>
    <Dialog :open="open" @update:open="!processing && (open = $event)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('Confirm breeding') }}</DialogTitle>
                <DialogDescription>{{ timing }}</DialogDescription>
            </DialogHeader>
            <p>
                {{
                    t(
                        'Each puppy needs a decision within 7 days after birth: keep it, sell it or send it to the kennel. Unclaimed puppies go to the kennel automatically.',
                    )
                }}
            </p>
            <p>
                {{
                    t('Breeding fee: {amount} coins', {
                        amount: number(price),
                    })
                }}
            </p>
            <InputError
                v-for="error in errors"
                :key="error"
                :message="error"
                role="alert"
            />
            <DialogFooter>
                <Button
                    variant="secondary"
                    :disabled="processing"
                    @click="open = false"
                    >{{ t('Cancel') }}</Button
                >
                <Button
                    :disabled="processing || Boolean(actionReason)"
                    @click="emit('confirm')"
                    ><Spinner v-if="processing" /><Heart
                        v-else
                        :size="16"
                        aria-hidden="true"
                    />{{
                        processing
                            ? t('Starting breeding...')
                            : t('Confirm breeding')
                    }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
