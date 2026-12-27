<?php

declare(strict_types=1);

namespace Modules\Treasury\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;

/**
 * What the privacy policy says about the treasury. In Spanish and written here, as the policy is only put
 * together in Spanish. It has no dependencies: the core also asks for it while the module is turned off.
 *
 * It never says that a law gives a number of years to keep the books. How long the names and the vouchers are
 * kept is the label of the site's own period, which RecordRetention follows: change both together. The days a copy of the vouchers lasts are
 * those of VoucherArchiveRules.
 */
final class TreasuryPolicyPieces extends AbstractPrivacyPolicyPieces
{
    /** The files of the vouchers are PDFs too, and the core only names the images */
    private const string VOUCHER_STORAGE = 'almacenamiento de los justificantes de la contabilidad';

    public function uses(): array
    {
        return [
            new PolicyUseDTO(
                key: 'treasury.accounting',
                title: 'Contabilidad de la asociación',
                data: 'Las anotaciones de los ingresos y gastos de la asociación, para llevar sus cuentas y presentarlas a la asamblea. Pueden llevar el nombre de quien paga, cobra o presta dinero, y lo que haga falta explicar en el concepto, en las notas o en la memoria de las cuentas. De las facturas y los tiques guardamos el número, la fecha, la identificación fiscal de quien los emite y el propio documento, o un enlace a él, con los datos que lleve. Cuando importamos los movimientos del banco, guardamos también el texto que escribe el banco, que puede llevar su nombre y otros datos. Tapamos los números de cuenta y de tarjeta que reconocemos. De los pagos que otras partes de la web pasan a la contabilidad no guardamos en ella quién pagó.',
                legalBasis: 'Cumplimiento de obligaciones legales. Las asociaciones deben llevar una contabilidad y someter sus cuentas a la asamblea (art. 6.1.c RGPD y art. 14 de la Ley Orgánica 1/2002).',
                legalBases: [PersonalDataLegalBasis::LegalObligation],
                mandatory: 'Los datos de una factura o de un tique, sí. Sin ellos no podemos justificar el pago. El resto se anota solo cuando hace falta para explicar un movimiento.',
                retention: 'La indicada en el apartado {{apartado_plazos}}.',
            ),
        ];
    }

    public function categories(): array
    {
        return [
            new PolicyCategoryDTO(
                label: 'Datos de la contabilidad',
                text: 'Nombre de quien paga, cobra o presta dinero, identificación fiscal de quien emite una factura, justificantes y texto de los movimientos del banco.',
            ),
        ];
    }

    public function retention(): array
    {
        return [
            new PolicyLineDTO('<strong>Contabilidad:</strong> Los importes, las fechas, los conceptos y las cuentas aprobadas no se borran con el paso del tiempo. El nombre de quien paga o cobra, las notas y los justificantes se conservan {{plazo_contabilidad}}. Cuando preparamos una copia con los justificantes de una subvención para presentarla, esa copia se borra de la web a los tres días.'),
            new PolicyLineDTO('<strong>Movimientos del banco:</strong> El texto que escribe el banco se borra cuando la asamblea aprueba las cuentas de ese ejercicio, o las del siguiente si el movimiento quedó sin resolver. Lo que se haya pasado a una anotación sigue en ella. Queda una huella que no permite recuperar el texto, para no importar dos veces lo mismo.'),
            new PolicyLineDTO('<strong>Historial de la contabilidad:</strong> Quién cambió qué y qué decía antes, {{plazo_registros}}. Aunque pase ese plazo, no se borra nada posterior a la última aprobación de las cuentas, ni antes de que se aprueben las primeras.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Los socios, que reciben las cuentas de cada año para aprobarlas en la asamblea y pueden pedir ver la contabilidad. Si la asociación publica sus cuentas, también quien las consulte.'),
            new PolicyLineDTO('Quien concede una subvención a la asociación, que recibe la lista de gastos de la actividad, con el concepto, quién cobró, su identificación fiscal y los datos de cada factura, y la memoria de lo que se hizo. Si los pide, recibe también las facturas y los tiques, con los datos que lleven.'),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('La contabilidad no cambia al darse de baja. Puede seguir llevando su nombre, a la vista de quien lleva las cuentas y de los socios que pidan verlas. Si usted hizo alguna anotación, su nombre deja de aparecer en ella cuando se borra su cuenta.'),
            new PolicyLineDTO('La web solo busca en la contabilidad su correo verificado. No puede reconocer su nombre, porque puede haber dos personas con el mismo. Si quiere saber si aparece, o que se retire, escriba a la asociación.'),
        ];
    }

    public function listItems(): array
    {
        return [
            // Who created or changed each thing: the legitimate interest of the source `treasury.actions`
            new PolicyListItemDTO(PolicyListSlot::ManagedThings, 'la contabilidad'),
            new PolicyListItemDTO(PolicyListSlot::Processors, self::VOUCHER_STORAGE),
            new PolicyListItemDTO(PolicyListSlot::OutsideEeaProviders, self::VOUCHER_STORAGE),
        ];
    }
}
