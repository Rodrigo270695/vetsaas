import { Printer } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    buildTicketPreviewUrl,
    normalizeTicketAncho,
    resolveTicketAncho,
} from '@/lib/ticket-ancho';
import type { TicketAnchoMm } from '@/lib/ticket-ancho';

export type TicketPrintDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** URL base del ticket (sin query de ancho). */
    ticketBaseUrl: string;
    /** Valor por defecto desde Configuración → General. */
    configAncho: TicketAnchoMm;
    title: string;
    description: string;
    iframeTitle: string;
    printLabel: string;
    autoPrint?: boolean;
    onAutoPrintConsumed?: () => void;
};

/**
 * Vista previa e impresión del ticket térmico.
 * El ancho es el de Configuración → General; no se vuelve a elegir en cada venta.
 */
export function TicketPrintDialog({
    open,
    onOpenChange,
    ticketBaseUrl,
    configAncho,
    title,
    description,
    iframeTitle,
    printLabel,
    autoPrint = false,
    onAutoPrintConsumed,
}: TicketPrintDialogProps) {
    const { t } = useTranslation(['common']);
    const iframeRef = useRef<HTMLIFrameElement>(null);
    const ancho = resolveTicketAncho(normalizeTicketAncho(configAncho));
    const [iframeBust, setIframeBust] = useState(0);

    useEffect(() => {
        if (open) {
            setIframeBust((value) => value + 1);
        }
    }, [open, configAncho]);

    const iframeSrc = useMemo(
        () =>
            buildTicketPreviewUrl(
                ticketBaseUrl,
                ancho,
                iframeBust,
                autoPrint,
            ),
        [ticketBaseUrl, ancho, iframeBust, autoPrint],
    );

    const imprimir = () => {
        const win = iframeRef.current?.contentWindow;

        if (win) {
            win.focus();
            win.print();
        }
    };

    const handleOpenChange = (next: boolean) => {
        onOpenChange(next);

        if (!next) {
            onAutoPrintConsumed?.();
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="flex max-h-[90vh] max-w-[calc(100%-1rem)] flex-col gap-3 p-4 sm:max-w-2xl sm:p-6">
                <DialogHeader className="shrink-0 space-y-1 pr-8 text-left">
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>

                <p className="shrink-0 text-[0.7rem] leading-snug text-muted-foreground">
                    {t('common:ticket_ancho.fixed', {
                        ancho: t(`common:ticket_ancho.${ancho}`),
                    })}
                </p>

                {open ? (
                    <iframe
                        ref={iframeRef}
                        title={iframeTitle}
                        src={iframeSrc}
                        className="min-h-[50vh] w-full flex-1 rounded-md border border-border bg-white"
                    />
                ) : null}

                <DialogFooter className="shrink-0 gap-2 sm:justify-between">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => handleOpenChange(false)}
                        className="cursor-pointer"
                    >
                        {t('common:actions.close')}
                    </Button>
                    <Button
                        type="button"
                        className="cursor-pointer gap-1.5"
                        onClick={imprimir}
                    >
                        <Printer className="size-4 shrink-0" aria-hidden />
                        {printLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
