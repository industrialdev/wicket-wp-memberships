import { useCallback, useEffect, useState } from "react";
import apiFetch from "@wordpress/api-fetch";
import { addQueryArgs } from "@wordpress/url";
import { API_URL } from "../../shared/constants";
import { fetchWcProducts } from "../../shared/services/api";
import { normalizeMembershipConfigPostToForm } from "../utils/formUtils";

const REQUEST_IDLE = { status: "idle", error: null };
const REQUEST_LOADING = { status: "loading", error: null };
const REQUEST_SUCCESS = { status: "success", error: null };

// The grace period product select is a react-select: it reads option.label.
const mapProductsToOptions = (products = []) =>
  products.map((product) => ({
    label: `${product.name} | ID: ${product.id}`,
    value: product.id,
  }));

const getInitialRecordRequest = (hasPostId) =>
  hasPostId ? REQUEST_LOADING : REQUEST_SUCCESS;

/**
 * Load a membership config and the list of products, and hold the form state.
 *
 * @param {Object}   args
 * @param {string}   args.postId        The config post ID. Empty for a new config.
 * @param {string}   args.configCptSlug The config post type slug.
 * @param {string[]} args.languageCodes Language codes of the site.
 * @param {Object}   args.defaultForm   The form of a new config.
 *
 * @return {Object} The form, its setter, the request states and the product options.
 */
export const useMembershipConfigBootstrap = ({
  postId,
  configCptSlug,
  languageCodes,
  defaultForm,
}) => {
  const hasPostId = Boolean(postId);
  const [form, setForm] = useState(defaultForm);
  const [recordRequest, setRecordRequest] = useState(
    getInitialRecordRequest(hasPostId),
  );
  const [productsRequest, setProductsRequest] = useState(REQUEST_IDLE);
  const [wcProductOptions, setWcProductOptions] = useState([]);

  const loadRecord = useCallback(async () => {
    if (!hasPostId) {
      setRecordRequest(REQUEST_SUCCESS);
      return;
    }

    setRecordRequest(REQUEST_LOADING);

    try {
      const post = await apiFetch({
        path: addQueryArgs(`${API_URL}/${configCptSlug}/${postId}`, {}),
      });

      setForm(normalizeMembershipConfigPostToForm(post, languageCodes));
      setRecordRequest(REQUEST_SUCCESS);
    } catch (error) {
      setRecordRequest({ status: "error", error });
    }
  }, [configCptSlug, hasPostId, languageCodes, postId]);

  const loadProducts = useCallback(async () => {
    setProductsRequest(REQUEST_LOADING);

    try {
      const products = await fetchWcProducts({
        status: "publish",
        per_page: 100,
      });

      setWcProductOptions(mapProductsToOptions(products));
      setProductsRequest(REQUEST_SUCCESS);
    } catch (error) {
      setProductsRequest({ status: "error", error });
    }
  }, []);

  useEffect(() => {
    setForm(defaultForm);
    setRecordRequest(getInitialRecordRequest(hasPostId));

    if (hasPostId) {
      loadRecord();
    }
  }, [defaultForm, hasPostId, loadRecord]);

  useEffect(() => {
    loadProducts();
  }, [loadProducts]);

  return {
    form,
    setForm,
    recordRequest,
    productsRequest,
    wcProductOptions,
    retryRecord: loadRecord,
    retryProducts: loadProducts,
    isRecordReady: !hasPostId || recordRequest.status === "success",
  };
};
