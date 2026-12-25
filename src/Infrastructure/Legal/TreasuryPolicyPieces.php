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
 * It never says that a law gives a number of years to keep the books, and it says that nothing deletes them
 * on its own: change it together with the code that would.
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
                data: 'Las anotaciones de los ingresos y gastos de la asociación, para llevar sus cuentas y presentarlas a la asamblea. Pueden llevar el nombre de quien paga, cobra o presta dinero, y lo que haga falta explicar en el concepto o en las notas. De las facturas y los tiques guardamos el número, la fecha, la identificación fiscal de quien los emite y el propio documento, con los datos que lleve. Cuando importamos los movimientos del banco, guardamos también el texto que escribe el banco, que puede llevar su nombre. Tapamos los números de cuenta y de tarjeta que reconocemos. De los pagos que otras partes de la web pasan a la contabilidad no guardamos en ella quién pagó.',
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
            new PolicyLineDTO('<strong>Contabilidad:</strong> Las anotaciones, los justificantes y las cuentas aprobadas no se borran solos. Se conservan mientras la asociación pueda tener que explicar o justificar sus cuentas.'),
            new PolicyLineDTO('<strong>Movimientos del banco:</strong> El texto que escribe el banco se borra cuando la asamblea aprueba las cuentas de ese ejercicio, o las del siguiente si el movimiento quedó sin resolver. Lo que se haya pasado a una anotación sigue en ella. Queda una huella que no permite recuperar el texto, para no importar dos veces lo mismo.'),
            new PolicyLineDTO('<strong>Historial de la contabilidad:</strong> Quién cambió qué y qué decía antes, {{plazo_registros}}. Lo posterior a la última aprobación de las cuentas se conserva hasta que se aprueben las siguientes.'),
        ];
    }

    public function recipients(): array
    {
        return [
            new PolicyLineDTO('Quien concede una subvención a la asociación, que recibe la lista de gastos de la actividad con el proveedor, su identificación fiscal y los datos de cada factura.'),
        ];
    }

    public function leaving(): array
    {
        return [
            new PolicyLineDTO('La contabilidad no cambia al darse de baja. Puede seguir llevando su nombre, a la vista de quien lleva las cuentas de la asociación. Si usted hizo alguna anotación, deja de aparecer su nombre en ella.'),
            new PolicyLineDTO('La web no puede reconocer sola si la contabilidad le nombra, porque puede haber dos personas con el mismo nombre. Si quiere saberlo, o que se retire su nombre, escriba a la asociación.'),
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
