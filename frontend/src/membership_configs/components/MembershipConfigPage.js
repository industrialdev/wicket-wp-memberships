import { useEffect, useMemo, useState } from "react";
import { __ } from "@wordpress/i18n";
import apiFetch from "@wordpress/api-fetch";
import AdminNoticeStack from "../../shared/components/AdminNoticeStack";
import AdminPageErrorBoundary from "../../shared/components/AdminPageErrorBoundary";
import { Wrap } from "../../shared/styled_elements";
import { API_URL } from "../../shared/constants";
import {
  getPrimaryErrorMessage,
  normalizeApiErrors,
} from "../../membership_bundle_configs/utils/formUtils";
import { useMembershipConfigBootstrap } from "../hooks/useMembershipConfigBootstrap";
import {
  buildMembershipConfigPayload,
  createDefaultForm,
  getMembershipConfigFormErrors,
} from "../utils/formUtils";
import MembershipConfigForm from "./MembershipConfigForm";

const MembershipConfigPageContent = ({
  configCptSlug,
  configListUrl,
  tierListUrl,
  tierCptSlug,
  postId,
  tierMdpUuids,
  languageCodes,
}) => {
  const languageCodesArray = useMemo(() => {
    const codes = String(languageCodes || "")
      .split(",")
      .map((code) => code.trim())
      .filter(Boolean);

    // At least one language code should always exist.
    return codes.length > 0 ? codes : ["en"];
  }, [languageCodes]);

  const defaultForm = useMemo(
    () => createDefaultForm(languageCodesArray),
    [languageCodesArray],
  );
  const [isSubmitting, setSubmitting] = useState(false);
  const [submitErrors, setSubmitErrors] = useState([]);
  const isEditing = Boolean(postId);

  const {
    form,
    setForm,
    recordRequest,
    productsRequest,
    wcProductOptions,
    retryRecord,
    retryProducts,
    isRecordReady,
  } = useMembershipConfigBootstrap({
    postId,
    configCptSlug,
    languageCodes: languageCodesArray,
    defaultForm,
  });

  const handleSubmit = async (event) => {
    event.preventDefault();

    const validationErrors = getMembershipConfigFormErrors(form).map((error) => ({
      id: `error-${error.field}`,
      field: error.field,
      message: error.message,
    }));
    setSubmitErrors(validationErrors);

    if (validationErrors.length > 0) {
      return;
    }

    setSubmitting(true);

    try {
      const response = await apiFetch({
        path: postId
          ? `${API_URL}/${configCptSlug}/${postId}`
          : `${API_URL}/${configCptSlug}`,
        method: "POST",
        data: buildMembershipConfigPayload(form),
      });

      if (response.id) {
        // Back to the list of configs.
        window.location.href = configListUrl;
        return;
      }

      setSubmitting(false);
    } catch (error) {
      setSubmitErrors(
        normalizeApiErrors(error).map((message, index) => ({
          id: `submit-error-${index}`,
          message,
        })),
      );
      setSubmitting(false);
    }
  };

  // An error of a field goes away as soon as the field is valid again, and stays away until the next save.
  useEffect(() => {
    const invalidFields = new Set(
      getMembershipConfigFormErrors(form).map((error) => error.field),
    );

    setSubmitErrors((errors) => {
      const remaining = errors.filter(
        (error) => !error.field || invalidFields.has(error.field),
      );

      return remaining.length === errors.length ? errors : remaining;
    });
  }, [form]);

  const notices = [
    ...(isEditing && recordRequest.status === "error"
      ? [
          {
            id: "record-error",
            status: "warning",
            message: getPrimaryErrorMessage(
              recordRequest.error,
              __(
                "The saved membership configuration could not be loaded. Retry to continue editing.",
                "wicket-memberships",
              ),
            ),
            action: {
              label: __("Retry loading", "wicket-memberships"),
              onClick: retryRecord,
            },
          },
        ]
      : []),
    ...(productsRequest.status === "error"
      ? [
          {
            id: "products-error",
            status: "warning",
            message: getPrimaryErrorMessage(
              productsRequest.error,
              __(
                "The list of products could not be loaded. Retry to select a grace period product.",
                "wicket-memberships",
              ),
            ),
            action: {
              label: __("Retry loading", "wicket-memberships"),
              onClick: retryProducts,
            },
          },
        ]
      : []),
    ...submitErrors.map((error) => ({
      id: error.id,
      status: "warning",
      message: error.message,
    })),
  ];

  return (
    <Wrap>
      <AdminNoticeStack notices={notices} />
      <MembershipConfigForm
        form={form}
        isEditing={isEditing}
        fieldErrors={Object.fromEntries(
          submitErrors
            .filter((error) => error.field)
            .map((error) => [error.field, error.message]),
        )}
        isRecordReady={isRecordReady}
        isSubmitting={isSubmitting}
        languageCodes={languageCodesArray}
        onSubmit={handleSubmit}
        postId={postId}
        setForm={setForm}
        tierCptSlug={tierCptSlug}
        tierListUrl={tierListUrl}
        tierMdpUuids={tierMdpUuids}
        wcProductOptions={wcProductOptions}
      />
    </Wrap>
  );
};

const MembershipConfigPage = (props) => {
  const [errorBoundaryResetKey, setErrorBoundaryResetKey] = useState(0);

  return (
    <div className="wrap">
      <h1 className="wp-heading-inline">
        {props.postId
          ? __("Edit Membership Configuration", "wicket-memberships")
          : __("Add New Membership Configuration", "wicket-memberships")}
      </h1>
      <hr className="wp-header-end" />

      <AdminPageErrorBoundary
        onReset={() => setErrorBoundaryResetKey((value) => value + 1)}
        resetKey={errorBoundaryResetKey}
      >
        <MembershipConfigPageContent
          key={errorBoundaryResetKey}
          {...props}
        />
      </AdminPageErrorBoundary>
    </div>
  );
};

export default MembershipConfigPage;
