<?php

namespace Akyos\FormBundle\Controller;

use Akyos\CoreBundle\Repository\CoreOptionsRepository;
use Akyos\CoreBundle\Services\CoreMailer;
use Akyos\FormBundle\Entity\ContactFormField;
use Akyos\FormBundle\Entity\ContactFormSubmission;
use Akyos\FormBundle\Entity\ContactFormSubmissionValue;
use Akyos\FormBundle\Form\ContactFormFieldType;
use Akyos\FormBundle\Form\NewContactFormFieldType;
use Akyos\FormBundle\Repository\ContactFormRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\UrlHelper;

#[Route(path: '/admin/contact/form/field', name: 'contact_form_field_')]
class ContactFormFieldController extends AbstractController
{
	use \Akyos\CoreBundle\Controller\DoctrineHelperTrait;

    protected $contactFormRepository;
    protected $request;
    protected $mailer;
    protected $coreOptionsRepository;
    protected $urlHelper;
    protected $entityManager;
    protected $containersub;

    public function __construct(
        ContactFormRepository $contactFormRepository,
        RequestStack $request,
        CoreMailer $mailer,
        CoreOptionsRepository $coreOptionsRepository,
        UrlHelper $urlHelper,
        ContainerInterface $containersub,
        EntityManagerInterface $entityManager
    )
    {
        $this->contactFormRepository = $contactFormRepository;
        $this->request = $request;
        $this->mailer = $mailer;
        $this->coreOptionsRepository = $coreOptionsRepository;
        $this->urlHelper = $urlHelper;
        $this->entityManager = $entityManager;
        $this->containersub = $containersub;
    }

    /**
     * @param Request $request
     * @param ContactFormField $contactFormField
     * @return Response
     */
    #[Route(path: '/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, ContactFormField $contactFormField): Response
    {
        $form = $this->createForm(NewContactFormFieldType::class, $contactFormField);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->getDoctrine()->getManager()->flush();

            return new Response('valid');
        }

        return $this->render('@AkyosForm/contact_form_field/edit.html.twig', [
            'el' => $contactFormField,
            'route' => 'contact_form_field',
            'form' => $form->createView(),
        ]);
    }

    /**
     * @param Request $request
     * @param ContactFormField $contactFormField
     * @return Response
     */
    #[Route(path: '/{id}', name: 'delete', methods: ['DELETE'])]
    public function delete(Request $request, ContactFormField $contactFormField): Response
    {
        if ($this->isCsrfTokenValid('delete'.$contactFormField->getId(), $request->request->get('_token'))) {
            $entityManager = $this->getDoctrine()->getManager();
            $entityManager->remove($contactFormField);
            $entityManager->flush();
        }

        return $this->redirectToRoute('contact_form_edit', [
            'id' => $contactFormField->getContactForm()->getId(),
        ]);
    }

    public function renderContactForm($idForm, $dynamicValues = [], $labels = true, $button_label = 'Envoyer', $object = null, $to = null, $formName = 'contact_form', $template = null, $formTemplate = null): Response
    {
        $contactform = $this->contactFormRepository->find($idForm);

        $coreOptions = $this->coreOptionsRepository->findAll();
        if($coreOptions) {
            $coreOptions = $coreOptions[0];
        }

        $form_email = $this->container->get('form.factory')->createNamedBuilder($formName, ContactFormFieldType::class, null, array(
            'fields' => $contactform->getContactFormFields(),
            'labels' => $labels,
            'dynamicValues' => $dynamicValues,
        ))->getForm();

        $object = ( $object != null ? $object : $contactform->getFormObject() );
        $to = explode(',', ( $to != null ? $to : $contactform->getFormTo() ));
        $template = ( $template != null ? $template : ( $contactform->getTemplate() ? 'emails/'.$contactform->getTemplate().'.html.twig' : '@AkyosForm/templates/email/default.html.twig' ) );
        $form_email->handleRequest($this->request->getCurrentRequest());

        if ($form_email->isSubmitted() && $form_email->isValid()) {
            $result = $contactform->getMail();
            $files=[];
            $sendMail = true;
            $contactFormSubmission = new ContactFormSubmission();
            $contactFormSubmission->setContactForm($contactform);
            $contactFormSubmissionFiles = [];

            /** @var ContactFormField $field */
            foreach ( $contactform->getContactFormFields() as $field ) {
                $data = $form_email->get($field->getSlug())->getData();
                $contactFormSubmissionValue = new ContactFormSubmissionValue();
                $contactFormSubmissionValue->setContactFormSubmission($contactFormSubmission);
                $contactFormSubmissionValue->setContactFormField($field);

                if($field->getExcludeRegex()) {
                    $regex = '/'.$field->getExcludeRegex().'/';
                    if (preg_match($regex, $data)) {
                        $sendMail = false;
                    }
                }

                if($field->getType() === "file") {
                    if($data){
                        $files[] = $data;
                        $originalFilename = pathinfo($data->getClientOriginalName(), PATHINFO_FILENAME);
                        $safeFilename = str_replace(' ', '', trim(htmlspecialchars($originalFilename)));
                        $newFilename = $safeFilename.'-'.uniqid('', true).'.'.$data->guessExtension();
                        try {
                            $data->move(
                                $this->getParameter('contact_form_files_directory'),
                                $newFilename
                            );
                            $contactFormSubmissionFiles[] = $this->getParameter('contact_form_files_directory').$newFilename;
                            $contactFormSubmissionValue->setValue($this->getParameter('contact_form_files_directory').$newFilename);
                        } catch (FileException $e) {
                            $sendMail = false;
                        }
                    }
                }

                if(is_array($data)) {
                    $data = implode(',', $data);
                }
                $result = str_replace('['.$field->getSlug().']', $data, $result);
                $object = str_replace('['.$field->getSlug().']', $data, $object);

                if($field->getType() !== "file") {
                    $contactFormSubmissionValue->setValue($data);
                }
                $this->entityManager->persist($contactFormSubmissionValue);
            }

            $host = $this->request->getCurrentRequest()->getHost();
            $host = explode('.', $host);
            if ((count($host) > 2) && ($host[0] === 'www')) {
                $host = $host[1].'.'.$host[2];
            } else {
                $host = implode('.', $host);
            }
	
			$body = $this->renderView($template, [
				'result' => $result,
				'form' => $contactform
			]);

            $contactFormSubmission->setObject($object);
            $contactFormSubmission->setSentFrom('noreply@'.$host);
            $contactFormSubmission->setSentTo(implode(',', $to));
            $contactFormSubmission->setBody($body);
            $contactFormSubmission->setFiles($contactFormSubmissionFiles);

            if(!empty($files)){
            	$attachments = [];
                foreach ($files as $file){
					$attachments[] = [
                    	'path' => $file->getRealPath(),
						'name' => $file->getClientOriginalName(),
					];
                }
            }
            if($sendMail) {
                try {
                    /** Pas le temps donc dégueux */
                    if (class_exists(\App\Form\HandleMailFormBundle::class) && method_exists(\App\Form\HandleMailFormBundle::class, 'handle')) {
                        $this->containersub->get('handle.mail.formbundle')->handle(
                            $to,
                            $object,
                            '',
                            $object,
                            $template,
                            null,
                            null,
                            null,
                            null,
                            [
                                'templateParams' => [
                                    'result' => $result,
                                    'form' => $contactform
                                ],
                                'attachments' => $attachments ?? null,
                            ],
                            null,
                            null,
                            $form_email,
                            $contactform
                        );
                    } else {
                        $this->mailer->sendMail(
                            $to,
                            $object,
                            '',
                            $object,
                            $template,
                            null,
                            null,
                            null,
                            null,
                            [
                                'templateParams' => [
                                    'result' => $result,
                                    'form' => $contactform
                                ],
                                'attachments' => $attachments ? $attachments : null,
                            ]
                        );
                    }
                    $this->entityManager->persist($contactFormSubmission);
                    $this->entityManager->flush();
                    $this->addFlash('success', 'Votre message a bien été envoyé.');
                } catch (\Exception $e) {
                    $this->addFlash('warning', "Une erreur est survenue lors de l'envoi du message, veuillez réessayer plus tard.".$e);
                }
            } else {
                $this->addFlash('danger', "Le formulaire n'est pas valide, veuillez vérifier votre saisie et réessayer.");
            }
        }

        if($form_email->isSubmitted() && !$form_email->isValid()) {
            $this->addFlash('warning', "Le formulaire n'est pas valide, veuillez vérifier votre saisie et réessayer.");
        }

        $formTemplate = ( $formTemplate != null ? $formTemplate : ( $contactform->getFormTemplate() ? 'forms/'.$contactform->getFormTemplate().'.html.twig' : '@AkyosForm/templates/render.html.twig' ) );

        return $this->render($formTemplate, [
            'button_label' => $button_label,
            'form_email' => $form_email->createView(),
        ]);
    }
}
